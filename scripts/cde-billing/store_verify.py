"""Private stdin/stdout verifier. No HTTP listener, secrets or receipts in logs."""
import json
import sys
import time
import signal
import base64
from pathlib import Path
from datetime import datetime
from urllib.parse import quote


def timestamp(value):
    return int(datetime.fromisoformat(value.replace('Z', '+00:00')).timestamp()) if value else 0


def google_snapshot(data, reference, environment, products):
    if ('testPurchase' in data) != (environment == 'sandbox'):
        raise ValueError('environment')
    lines = data.get('lineItems', [])
    items = [x for x in lines if x.get('productId') in products]
    state = data.get('subscriptionState')
    # A deferred change can include the future item, which has not been purchased yet.
    if len(lines) > 1 and state == 'SUBSCRIPTION_STATE_EXPIRED':
        # A replaced subscription can retain both historical periods. Only a
        # uniquely latest owned line can describe the final, expired plan.
        owned = [line for line in lines if line.get('latestSuccessfulOrderId')]
        now = int(time.time())
        periods = [(timestamp(line.get('expiryTime')), line) for line in owned]
        if not periods or any(end <= 0 or end > now or line.get('productId') not in products
                              for end, line in periods):
            raise ValueError('product')
        last = max(end for end, _ in periods)
        items = [line for end, line in periods if end == last]
        # Google can report the same final order and expiry on both sides
        # of a deferred switch. Both lines must identify the same predecessor.
        if len(items) == len(lines) == 2 and data.get('linkedPurchaseToken'):
            a, b = items
            previous = (a.get('itemReplacement') or {}).get('productId')
            if (previous and previous == (b.get('itemReplacement') or {}).get('productId')
                    and a['expiryTime'] == b['expiryTime']
                    and a['latestSuccessfulOrderId'] == b['latestSuccessfulOrderId']
                    and previous in (a['productId'], b['productId'])):
                items = [line for line in items if line['productId'] != previous]
    elif len(items) > 1:
        items = [x for x in items if x.get('latestSuccessfulOrderId') and timestamp(x.get('expiryTime')) > int(time.time())]
    if len(items) != 1:
        raise ValueError('product')
    item = items[0]
    configured = products[item['productId']]
    base = item.get('offerDetails', {}).get('basePlanId', '')
    if configured.get('base_plan_id', '') != base:
        raise ValueError('base_plan')
    offer = item.get('offerDetails', {}).get('offerId', '')
    if not isinstance(offer, str) or (offer and offer != configured.get('trial_offer_id')):
        raise ValueError('offer')
    status = {'SUBSCRIPTION_STATE_ACTIVE': 'active', 'SUBSCRIPTION_STATE_IN_GRACE_PERIOD': 'grace',
              'SUBSCRIPTION_STATE_CANCELED': 'cancelled', 'SUBSCRIPTION_STATE_EXPIRED': 'expired',
              'SUBSCRIPTION_STATE_ON_HOLD': 'hold', 'SUBSCRIPTION_STATE_PAUSED': 'paused',
              'SUBSCRIPTION_STATE_PENDING': 'pending', 'SUBSCRIPTION_STATE_PENDING_PURCHASE_CANCELED': 'expired'}.get(state)
    if status is None:
        raise ValueError('state')
    if offer and status in ('active', 'grace', 'cancelled', 'hold', 'paused') and timestamp(data.get('startTime')) <= 0:
        raise ValueError('trial_start')
    if 'replacementCancellation' in data.get('canceledStateContext', {}):
        status = 'replaced'
    return dict(provider='google', environment=environment, reference=reference,
                linked_reference=data.get('linkedPurchaseToken') if state not in ('SUBSCRIPTION_STATE_PENDING', 'SUBSCRIPTION_STATE_PENDING_PURCHASE_CANCELED') else None, product_id=item['productId'], base_plan_id=base,
                offer_id=offer,
                trial_used=bool(offer and timestamp(data.get('startTime')) > 0 and state not in ('SUBSCRIPTION_STATE_PENDING', 'SUBSCRIPTION_STATE_PENDING_PURCHASE_CANCELED')),
                account_token=data.get('externalAccountIdentifiers', {}).get('obfuscatedExternalAccountId'),
                status=status, expires_at=timestamp(item.get('expiryTime')),
                auto_renew=bool(item.get('autoRenewingPlan', {}).get('autoRenewEnabled')), checked_at=int(time.time()))


def verify_google(cfg, body):
    from google.oauth2 import service_account
    from google.auth.transport.requests import AuthorizedSession
    credentials = service_account.Credentials.from_service_account_file(cfg['service_account_file'], scopes=['https://www.googleapis.com/auth/androidpublisher'])
    # Credential endpoints are configured by administrators; reject custom token endpoints.
    if credentials._token_uri != 'https://oauth2.googleapis.com/token':
        raise ValueError('credential_endpoint')
    session = AuthorizedSession(credentials)
    url = 'https://androidpublisher.googleapis.com/androidpublisher/v3/applications/' + quote(cfg['package_id'], safe='') + '/purchases/subscriptionsv2/tokens/' + quote(body['reference'], safe='')
    response = session.get(url, timeout=12, allow_redirects=False)
    if response.status_code != 200:
        raise ValueError('provider')
    data = response.json()
    # La clasificación se basa en la respuesta autenticada de Google, nunca en el aviso.
    if body.get('action') == 'notification_lookup':
        if not isinstance(data, dict) or not data.get('subscriptionState') or not data.get('lineItems'):
            raise ValueError('provider')
        if 'testPurchase' in data and not isinstance(data['testPurchase'], dict):
            raise ValueError('provider')
        if ('testPurchase' in data) != (cfg['environment'] == 'sandbox'):
            return {'other_environment': True}
    result = google_snapshot(data, body['reference'], cfg['environment'], cfg['products'])
    if body.get('action') == 'acknowledge' and data.get('acknowledgementState') == 'ACKNOWLEDGEMENT_STATE_PENDING':
        if result['status'] not in ('active', 'grace', 'cancelled') or result['expires_at'] <= int(time.time()):
            raise ValueError('not_purchased')
        url = 'https://androidpublisher.googleapis.com/androidpublisher/v3/applications/' + quote(cfg['package_id'], safe='') + '/purchases/subscriptions/' + quote(result['product_id'], safe='') + '/tokens/' + quote(body['reference'], safe='') + ':acknowledge'
        ack = session.post(url, json={}, timeout=12, allow_redirects=False)
        if ack.status_code not in (200, 204):
            raise ValueError('acknowledgement')
    return result


def apple_offer(tx, products):
    """Only the verified, original free trial marks an account as used."""
    from appstoreserverlibrary.models.OfferType import OfferType
    from appstoreserverlibrary.models.OfferDiscountType import OfferDiscountType
    if tx.offerType is None and tx.rawOfferType is None and tx.rawOfferDiscountType is None:
        return ''
    product = products.get(tx.productId, {})
    if (tx.offerType != OfferType.INTRODUCTORY_OFFER or tx.offerDiscountType != OfferDiscountType.FREE_TRIAL
            or tx.offerPeriod not in (None, 'P1W', 'P7D') or not product.get('trial_offer_id')):
        raise ValueError('offer')
    return product['trial_offer_id']


def verify_apple(cfg, body):
    from appstoreserverlibrary.api_client import AppStoreServerAPIClient
    from appstoreserverlibrary.signed_data_verifier import SignedDataVerifier
    from appstoreserverlibrary.models.Environment import Environment
    environment = Environment.SANDBOX if cfg['environment'] == 'sandbox' else Environment.PRODUCTION
    verifier = SignedDataVerifier([Path(p).read_bytes() for p in cfg['root_certificates']], True, environment, cfg['bundle_id'], cfg.get('app_apple_id'))
    client = AppStoreServerAPIClient(Path(cfg['private_key_file']).read_bytes(), cfg['key_id'], cfg['issuer_id'], cfg['bundle_id'], environment)
    if body.get('action') == 'exclude_intro':
        from appstoreserverlibrary.jws_signature_creator import IntroductoryOfferEligibilitySignatureCreator
        if (environment != Environment.SANDBOX or cfg.get('rehearsal_enabled') is not True
                or body['product_id'] not in cfg['products'] or not body['reference']):
            raise ValueError('eligibility')
        app = verifier.verify_and_decode_app_transaction(
            client.get_app_transaction_info(body['reference']).signedAppTransactionInfo)
        if app.appTransactionId != body['reference']:
            raise ValueError('app_transaction')
        signer = IntroductoryOfferEligibilitySignatureCreator(
            Path(cfg['private_key_file']).read_bytes(), cfg['key_id'], cfg['issuer_id'], cfg['bundle_id'])
        return {'introductory_offer_jws': signer.create_signature(body['product_id'], False, app.appTransactionId)}
    transaction = verifier.verify_and_decode_signed_transaction(client.get_transaction_info(body['reference']).signedTransactionInfo)
    if (transaction.productId not in cfg['products'] or transaction.subscriptionGroupIdentifier != cfg['subscription_group_id']
            or transaction.transactionId != body['reference'] or not transaction.originalTransactionId or not transaction.appAccountToken):
        raise ValueError('product')
    original = transaction
    if transaction.transactionId != transaction.originalTransactionId:
        original = verifier.verify_and_decode_signed_transaction(
            client.get_transaction_info(transaction.originalTransactionId).signedTransactionInfo)
    if (original.transactionId != transaction.originalTransactionId or original.productId not in cfg['products']
            or original.subscriptionGroupIdentifier != cfg['subscription_group_id']
            or (original.appAccountToken or '').lower() != transaction.appAccountToken.lower()):
        raise ValueError('original_transaction')
    original_offer = apple_offer(original, cfg['products'])
    result = client.get_all_subscription_statuses(transaction.originalTransactionId)
    candidates = []
    for group in result.data or []:
        for item in group.lastTransactions or []:
            tx = verifier.verify_and_decode_signed_transaction(item.signedTransactionInfo)
            renewal = verifier.verify_and_decode_renewal_info(item.signedRenewalInfo)
            if tx.originalTransactionId != transaction.originalTransactionId or tx.productId not in cfg['products']:
                continue
            if (renewal.originalTransactionId != tx.originalTransactionId or tx.subscriptionGroupIdentifier != cfg['subscription_group_id']
                    or (tx.appAccountToken or '').lower() != transaction.appAccountToken.lower()):
                raise ValueError('renewal')
            # Trial history survives renewals, but only the latest signed transaction
            # tells us whether this period itself is on an introductory offer.
            current_offer = apple_offer(tx, cfg['products'])
            offer = current_offer or original_offer
            status = {1:'active',2:'expired',3:'hold',4:'grace',5:'revoked'}.get(item.status.value if hasattr(item.status,'value') else item.status)
            if not status:
                raise ValueError('status')
            if tx.revocationDate:
                status = 'revoked'
            expiry = (renewal.gracePeriodExpiresDate if status == 'grace' else tx.expiresDate) or 0
            candidates.append(dict(provider='apple', environment=cfg['environment'], reference=tx.originalTransactionId,
                                   linked_reference=None, product_id=tx.productId, base_plan_id='', account_token=tx.appAccountToken,
                                   status=status, expires_at=int(expiry/1000), offer_id=offer, trial_used=bool(offer),
                                   current_offer_id=current_offer,
                                   auto_renew=renewal.autoRenewStatus == 1, checked_at=int(time.time())))
    if len(candidates) != 1:
        raise ValueError('subscription')
    return candidates[0]


def verify_notification(provider, cfg, body):
    notification = body['notification']
    if provider == 'apple':
        from appstoreserverlibrary.signed_data_verifier import SignedDataVerifier
        from appstoreserverlibrary.models.Environment import Environment
        env = Environment.SANDBOX if cfg['environment'] == 'sandbox' else Environment.PRODUCTION
        verifier = SignedDataVerifier([Path(p).read_bytes() for p in cfg['root_certificates']], True, env, cfg['bundle_id'], cfg.get('app_apple_id'))
        decoded = verifier.verify_and_decode_notification(notification['signedPayload'])
        if getattr(decoded.notificationType, 'value', decoded.notificationType) == 'TEST':
            return {'reference': ''}
        tx = verifier.verify_and_decode_signed_transaction(decoded.data.signedTransactionInfo)
        if tx.productId not in cfg['products'] or tx.subscriptionGroupIdentifier != cfg['subscription_group_id']:
            raise ValueError('product')
        return {'reference': tx.originalTransactionId}
    from google.oauth2.id_token import verify_oauth2_token
    from google.auth.transport.requests import Request
    header = body.get('authorization', '')
    if not header.startswith('Bearer '):
        raise ValueError('authorization')
    claims = verify_oauth2_token(header[7:], Request(), cfg['notification_audience'])
    if claims.get('email') != cfg['notification_service_account'] or claims.get('email_verified') is not True:
        raise ValueError('sender')
    data = json.loads(base64.b64decode(notification['message']['data'], validate=True))
    if data.get('packageName') != cfg['package_id']:
        raise ValueError('package')
    if 'testNotification' in data:
        return {'reference': ''}
    if 'voidedPurchaseNotification' in data:
        voided = data['voidedPurchaseNotification']
        if voided.get('productType') == 2:
            return {'reference': ''}  # CDE no vende productos de pago único.
        if voided.get('productType') != 1:
            raise ValueError('product_type')
        # El aviso no revoca por sí mismo: WordPress consulta de nuevo Google Play.
        return {'reference': voided['purchaseToken']}
    return {'reference': data['subscriptionNotification']['purchaseToken']}


def action_enabled(provider, selected, action):
    if selected.get('enabled') is True:
        return True
    return (provider == 'google' and action in ('notification', 'notification_lookup')
            and selected.get('notifications_enabled') is True
            and bool(selected.get('notification_service_account')) and bool(selected.get('notification_audience')))


def main():
    signal.alarm(25)
    body = json.loads(sys.stdin.read(32769))
    cfg = json.loads(Path(sys.argv[1]).read_text())
    provider = body['provider']
    selected = cfg[provider]
    if not action_enabled(provider, selected, body.get('action')) or selected.get('environment') not in ('sandbox','production'):
        raise ValueError('disabled')
    # The caller derives the expected environment from WordPress, never from the user.
    if selected['environment'] != body['environment']:
        raise ValueError('environment')
    if body.get('action') == 'notification':
        print(json.dumps(verify_notification(provider, selected, body)))
        return
    actions = ('verify', 'acknowledge', 'notification_lookup') if provider == 'google' else ('verify','exclude_intro')
    if body.get('action', 'verify') not in actions:
        raise ValueError('action')
    result = verify_apple(selected, body) if provider == 'apple' else verify_google(selected, body) if provider == 'google' else None
    if result is None:
        raise ValueError('provider')
    print(json.dumps(result))


if __name__ == '__main__':
    try:
        main()
    except Exception:
        print(json.dumps({'error':'verification_unavailable'}))
        sys.exit(1)
