import unittest
import copy
import json
import base64
import time
from unittest.mock import patch
from store_verify import action_enabled, google_snapshot, verify_apple, verify_google, verify_notification
PRODUCTS = {'synthetic.month': {'level_id': 11, 'base_plan_id': 'synthetic-month'}}
BASE = {'testPurchase': {}, 'subscriptionState': 'SUBSCRIPTION_STATE_ACTIVE', 'lineItems': [{'productId': 'synthetic.month', 'expiryTime': '2099-01-01T00:00:00Z', 'offerDetails': {'basePlanId': 'synthetic-month'}, 'autoRenewingPlan': {'autoRenewEnabled': True}, 'latestSuccessfulOrderId': 'synthetic-order'}], 'externalAccountIdentifiers': {'obfuscatedExternalAccountId': 'synthetic-account'}}
class GoogleSnapshots(unittest.TestCase):
    def test_states(self):
        for state, expected in [('ACTIVE','active'),('IN_GRACE_PERIOD','grace'),('CANCELED','cancelled'),('ON_HOLD','hold'),('PAUSED','paused'),('PENDING','pending'),('EXPIRED','expired'),('PENDING_PURCHASE_CANCELED','expired')]:
            d=copy.deepcopy(BASE);d['subscriptionState']='SUBSCRIPTION_STATE_'+state
            self.assertEqual(google_snapshot(d,'token','sandbox',PRODUCTS)['status'],expected)
    def test_wrong_environment(self):
        with self.assertRaises(ValueError): google_snapshot(BASE,'token','production',PRODUCTS)
        d=copy.deepcopy(BASE);del d['testPurchase']
        with self.assertRaises(ValueError): google_snapshot(d,'token','sandbox',PRODUCTS)
    def test_unknown_product_base_and_state(self):
        for change in ('product','base','state'):
            d=copy.deepcopy(BASE)
            if change=='product':d['lineItems'][0]['productId']='other'
            if change=='base':d['lineItems'][0]['offerDetails']['basePlanId']='other'
            if change=='state':d['subscriptionState']='new-unknown-state'
            with self.assertRaises(ValueError):google_snapshot(d,'token','sandbox',PRODUCTS)
    def test_future_deferred_item_not_granted(self):
        d=copy.deepcopy(BASE);future=copy.deepcopy(d['lineItems'][0]);future.pop('latestSuccessfulOrderId');d['lineItems'].append(future)
        self.assertEqual(google_snapshot(d,'token','sandbox',PRODUCTS)['product_id'],'synthetic.month')
    def test_pending_replacement_does_not_revoke_old_purchase(self):
        for state in ('PENDING','PENDING_PURCHASE_CANCELED'):
            d=copy.deepcopy(BASE);d['linkedPurchaseToken']='old';d['subscriptionState']='SUBSCRIPTION_STATE_'+state
            self.assertIsNone(google_snapshot(d,'token','sandbox',PRODUCTS)['linked_reference'])
    def test_active_replacement_invalidates_old_reference(self):
        d=copy.deepcopy(BASE);d['linkedPurchaseToken']='old';self.assertEqual(google_snapshot(d,'new','sandbox',PRODUCTS)['linked_reference'],'old')
        d['canceledStateContext']={'replacementCancellation':{}};self.assertEqual(google_snapshot(d,'old','sandbox',PRODUCTS)['status'],'replaced')
    def test_pending_without_expiry_is_not_fabricated(self):
        d=copy.deepcopy(BASE);d['subscriptionState']='SUBSCRIPTION_STATE_PENDING';d['lineItems'][0].pop('expiryTime')
        self.assertEqual(google_snapshot(d,'token','sandbox',PRODUCTS)['expires_at'],0)
class ExpiredReplacement(unittest.TestCase):
    def setUp(self):
        self.products = {**PRODUCTS, 'synthetic.year': {'level_id': 13, 'base_plan_id': 'year'}}
        self.data = copy.deepcopy(BASE)
        self.data['subscriptionState'] = 'SUBSCRIPTION_STATE_EXPIRED'
        self.data['linkedPurchaseToken'] = 'old'
        self.old = self.data['lineItems'][0]
        self.old['expiryTime'] = '2020-01-01T10:00:00Z'
        self.last = dict(self.old, productId='synthetic.year', expiryTime='2020-01-01T10:30:00Z',
                         offerDetails={'basePlanId': 'year'}, latestSuccessfulOrderId='second',
                         autoRenewingPlan={'autoRenewEnabled':False})
        self.data['lineItems'].append(self.last)

    def snapshot(self):
        return google_snapshot(self.data,'replacement','sandbox',self.products)

    def test_expired_replacement_in_either_order(self):
        for _ in range(2):
            self.data['lineItems'].reverse()
            result = self.snapshot()
            self.assertEqual((result['product_id'], result['status'], result['linked_reference']),
                             ('synthetic.year','expired','old'))
            self.assertFalse(result['trial_used'] or result['auto_renew'])
            self.assertLess(result['expires_at'], time.time())

    def test_unpurchased_line_cannot_become_destination(self):
        self.last.pop('latestSuccessfulOrderId')
        self.last.pop('expiryTime')
        self.assertEqual(self.snapshot()['product_id'],'synthetic.month')
        self.old.pop('latestSuccessfulOrderId')
        with self.assertRaises(ValueError): self.snapshot()

    def test_tied_missing_future_or_unrecognized_periods_are_rejected(self):
        for change in ({'expiryTime':self.old['expiryTime']},{'expiryTime':None},
                       {'expiryTime':'2099-01-01T00:00:00Z'}, {'productId':'unknown'},
                       {'offerDetails':{'basePlanId':'other'}}):
            with self.subTest(change=change):
                self.data['lineItems']=[self.old,dict(self.last,**change)]
                with self.assertRaises(ValueError): self.snapshot()

    def test_expired_lines_never_imply_a_current_entitlement(self):
        for state in ('ACTIVE','IN_GRACE_PERIOD','PENDING','ON_HOLD','PAUSED','CANCELED'):
            self.data['subscriptionState']='SUBSCRIPTION_STATE_'+state
            with self.assertRaises(ValueError): self.snapshot()

    def test_equal_period_and_order_with_explicit_replaced_product(self):
        self.old.update(expiryTime=self.last['expiryTime'], latestSuccessfulOrderId=self.last['latestSuccessfulOrderId'])
        for line in (self.old,self.last):
            line['itemReplacement']={'productId':'synthetic.month'}
        for _ in range(2):
            self.data['lineItems'].reverse()
            result=self.snapshot()
            self.assertEqual((result['product_id'],result['status']),('synthetic.year','expired'))
            self.assertFalse(result['auto_renew'])
        for change in ({'itemReplacement':{}},{'itemReplacement':{'productId':'synthetic.year'}},
                       {'latestSuccessfulOrderId':'other'}, {'productId':'synthetic.month'}):
            with self.subTest(change=change):
                self.data['lineItems']=[self.old,dict(self.last,**change)]
                with self.assertRaises(ValueError): self.snapshot()
        self.data['lineItems']=[self.old,self.last]
        self.data.pop('linkedPurchaseToken')
        with self.assertRaises(ValueError): self.snapshot()

class SharedTrialSnapshots(unittest.TestCase):
    def snapshot(self, state='ACTIVE', started=True, offer='prueba-7-dias'):
        d=copy.deepcopy(BASE)
        d['subscriptionState']='SUBSCRIPTION_STATE_'+state
        d['lineItems'][0]['offerDetails']['offerId']=offer
        if started:d['startTime']='2026-09-01T00:00:00Z'
        products=copy.deepcopy(PRODUCTS);products['synthetic.month']['trial_offer_id']='prueba-7-dias'
        return google_snapshot(d,'synthetic-trial','sandbox',products)
    def test_trial_is_preserved_after_renewal_cancellation_and_expiry(self):
        for state in ('ACTIVE','IN_GRACE_PERIOD','CANCELED','EXPIRED','ON_HOLD','PAUSED'):
            s=self.snapshot(state);self.assertTrue(s['trial_used']);self.assertEqual(s['offer_id'],'prueba-7-dias')
    def test_pending_and_cancelled_pending_never_consume_trial(self):
        for state in ('PENDING','PENDING_PURCHASE_CANCELED'):
            self.assertFalse(self.snapshot(state,False)['trial_used'])
    def test_wrong_offer_and_unproven_trial_start_are_rejected(self):
        with self.assertRaises(ValueError):self.snapshot(offer='unauthorized')
        with self.assertRaises(ValueError):self.snapshot(started=False)
    def test_base_plan_is_not_a_trial(self):
        self.assertFalse(self.snapshot(offer='')['trial_used'])
class UntrustedNotifications(unittest.TestCase):
    def test_google_requires_signed_identity(self):
        with self.assertRaises(ValueError):verify_notification('google',{}, {'notification':{},'authorization':''})
    def test_apple_rejects_unsigned_payload(self):
        # This invokes Apple's real JWS verifier, not a mocked cryptographic check.
        from appstoreserverlibrary.signed_data_verifier import VerificationException
        with self.assertRaises(VerificationException):verify_notification('apple',{'root_certificates':[],'environment':'sandbox','bundle_id':'org.example.synthetic'}, {'notification':{'signedPayload':'unsigned'}})
class NotificationOnly(unittest.TestCase):
    def test_only_notification_actions_for_google(self):
        cfg = {'enabled': False, 'notifications_enabled': True,
               'notification_audience': 'https://example.invalid/google',
               'notification_service_account': 'push@example.invalid'}
        for action in ('notification', 'notification_lookup'):
            self.assertTrue(action_enabled('google', cfg, action))
            self.assertFalse(action_enabled('apple', cfg, action))
            for required in ('notifications_enabled', 'notification_audience', 'notification_service_account'):
                self.assertFalse(action_enabled('google', {**cfg, required: None}, action))
        for action in ('verify', 'acknowledge', None, 'purchase'):
            self.assertFalse(action_enabled('google', cfg, action))

    def test_opt_in_required(self):
        for flag in (None, False, 'true', 1):
            self.assertFalse(action_enabled('google', {'enabled': False, 'notifications_enabled': flag,
                'notification_audience': 'aud', 'notification_service_account': 'test'}, 'notification'))
        self.assertTrue(action_enabled('google', {'enabled': True}, 'verify'))


class GoogleEnvironmentRouting(unittest.TestCase):
    def lookup(self, env, data, status=200, action='notification_lookup'):
        cfg = {'service_account_file': 'unused', 'package_id': 'org.example.synthetic',
               'environment': env, 'products': PRODUCTS}
        with patch('google.oauth2.service_account.Credentials.from_service_account_file') as credentials, \
                patch('google.auth.transport.requests.AuthorizedSession') as session:
            credentials.return_value._token_uri = 'https://oauth2.googleapis.com/token'
            response = session.return_value.get.return_value
            response.status_code = status
            response.json.return_value = data
            result = verify_google(cfg, {'action': action, 'reference': 'synthetic'})
            session.return_value.post.assert_not_called()
            return result

    def test_only_authenticated_lookup_can_ignore_other_environment(self):
        live = copy.deepcopy(BASE)
        del live['testPurchase']
        for env, local, foreign in [('production', live, BASE), ('sandbox', BASE, live)]:
            self.assertEqual(self.lookup(env, foreign), {'other_environment': True})
            self.assertEqual(self.lookup(env, local)['status'], 'active')
            for action in ['verify', 'acknowledge']:
                with self.assertRaises(ValueError):
                    self.lookup(env, foreign, action=action)

    def test_provider_errors_are_not_ignored(self):
        for status in (401, 403, 404, 429, 500):
            with self.assertRaises(ValueError):
                self.lookup('production', BASE, status)
        for data in ({}, None, {'testPurchase': {}}, {**BASE, 'testPurchase': None}):
            with self.assertRaises(ValueError):
                self.lookup('sandbox', data)


class GoogleNotificationRouting(unittest.TestCase):
    cfg = {'package_id': 'org.example.synthetic', 'notification_audience': 'https://example.invalid/notice', 'notification_service_account': 'synthetic@example.invalid'}
    def notice(self, data, claims=None):
        body = {'authorization': 'Bearer synthetic', 'notification': {'message': {'data': base64.b64encode(json.dumps(data).encode()).decode()}}}
        identity = claims or {'email': self.cfg['notification_service_account'], 'email_verified': True}
        with patch('google.oauth2.id_token.verify_oauth2_token', return_value=identity) as verify:
            result = verify_notification('google', self.cfg, body)
            self.assertEqual(verify.call_args.args[2], self.cfg['notification_audience'])
            return result
    def test_subscription_and_voided_events_trigger_recheck(self):
        for event in [{'subscriptionNotification': {'purchaseToken': 'synthetic'}}, {'voidedPurchaseNotification': {'productType': 1, 'purchaseToken': 'synthetic'}}]:
            self.assertEqual(self.notice({'packageName': self.cfg['package_id'], **event}), {'reference': 'synthetic'})
    def test_test_and_one_time_voided_do_not_grant_access(self):
        for event in [{'testNotification': {}}, {'voidedPurchaseNotification': {'productType': 2, 'purchaseToken': 'synthetic'}}]:
            self.assertEqual(self.notice({'packageName': self.cfg['package_id'], **event}), {'reference': ''})
    def test_wrong_sender_or_package_rejected(self):
        data = {'packageName': self.cfg['package_id'], 'testNotification': {}}
        for identity in [{'email': 'other@example.invalid', 'email_verified': True}, {'email': self.cfg['notification_service_account'], 'email_verified': False}]:
            with self.assertRaises(ValueError): self.notice(data, identity)
        with self.assertRaises(ValueError): self.notice({**data, 'packageName': 'other'})
    def test_unknown_voided_type_rejected(self):
        with self.assertRaises(ValueError): self.notice({'packageName': self.cfg['package_id'], 'voidedPurchaseNotification': {'productType': 999, 'purchaseToken': 'synthetic'}})

class AppleSandbox(unittest.TestCase):
    def setUp(self):
        from types import SimpleNamespace
        from appstoreserverlibrary.models.JWSTransactionDecodedPayload import JWSTransactionDecodedPayload
        self.cfg = dict(environment='sandbox', bundle_id='org.example.app', subscription_group_id='group',
                        private_key_file='unused', key_id='test', issuer_id='test', root_certificates=[],
                        rehearsal_enabled=True, products={'month':{'trial_offer_id':'week'}})
        self.original = JWSTransactionDecodedPayload(transactionId='1', originalTransactionId='1', productId='month',
            appAccountToken='test-account', subscriptionGroupIdentifier='group', rawOfferType=1,
            rawOfferDiscountType='FREE_TRIAL', offerPeriod='P1W')
        self.latest = JWSTransactionDecodedPayload(transactionId='2', originalTransactionId='1', productId='month',
            appAccountToken='test-account', subscriptionGroupIdentifier='group', expiresDate=2000000000000)
        self.item = SimpleNamespace(signedTransactionInfo='2', signedRenewalInfo='renewal', status=1)
        self.renewal = SimpleNamespace(originalTransactionId='1',autoRenewStatus=1)
        def fake(target):
            mock = patch(target)
            self.addCleanup(mock.stop)
            return mock.start()
        fake('store_verify.Path.read_bytes').return_value=b'fixture'
        self.client = fake('appstoreserverlibrary.api_client.AppStoreServerAPIClient').return_value
        self.verifier = fake('appstoreserverlibrary.signed_data_verifier.SignedDataVerifier').return_value
        self.client.get_transaction_info.side_effect=lambda ref:SimpleNamespace(signedTransactionInfo=ref)
        self.client.get_all_subscription_statuses.return_value=SimpleNamespace(data=[SimpleNamespace(lastTransactions=[self.item])])
        self.verifier.verify_and_decode_signed_transaction.side_effect={'1':self.original,'2':self.latest}.__getitem__
        self.verifier.verify_and_decode_renewal_info.return_value=self.renewal

    def test_trial_survives_renewal_and_expiry(self):
        for state, expected in [(1,'active'),(2,'expired'),(3,'hold'),(5,'revoked')]:
            self.item.status = state
            data = verify_apple(self.cfg, {'reference':'2'})
            self.assertEqual((data['trial_used'], data['offer_id'], data['status'], data['reference']), (True,'week',expected,'1'))
        self.assertTrue(verify_apple(self.cfg, {'reference':'1'})['trial_used'])

    def test_rejoin_distinguishes_current_offer_from_original_trial(self):
        for ref in ('1', '2'):
            data = verify_apple(self.cfg, {'reference':ref})
            self.assertEqual((data['trial_used'],data['offer_id'],data['current_offer_id']), (True,'week',''))
        self.item.signedTransactionInfo = '1'
        self.assertEqual(verify_apple(self.cfg, {'reference':'1'})['current_offer_id'], 'week')

    def test_regular_renewal_does_not_invent_trial(self):
        self.original.rawOfferType = self.original.rawOfferDiscountType = None
        self.assertFalse(verify_apple(self.cfg, {'reference':'2'})['trial_used'])

    def test_foreign_or_unexpected_transactions_rejected(self):
        for obj, key, value in [(self.latest,'subscriptionGroupIdentifier','X'),(self.latest,'appAccountToken','other'),
                                (self.original,'productId','X'),(self.original,'offerPeriod','P1M'),
                                (self.original,'rawOfferDiscountType','PAY_UP_FRONT'),(self.renewal,'originalTransactionId','3')]:
            old=getattr(obj,key)
            setattr(obj,key,value)
            with self.assertRaises(ValueError):
                verify_apple(self.cfg, {'reference':'2'})
            setattr(obj,key,old)

    def test_signed_exclusion_only_for_verified_sandbox_installation(self):
        request = {'reference':'installation','action':'exclude_intro','product_id':'month'}
        app = self.verifier.verify_and_decode_app_transaction.return_value
        app.appTransactionId = 'installation'
        with patch('appstoreserverlibrary.jws_signature_creator.IntroductoryOfferEligibilitySignatureCreator') as signer:
            sign = signer.return_value.create_signature
            sign.return_value='a.b.c'
            self.assertEqual(verify_apple(self.cfg, request), {'introductory_offer_jws':'a.b.c'})
            for change in [{'environment':'production'}, {'rehearsal_enabled':False}, {'products':{}}]:
                with self.assertRaises(ValueError): verify_apple({**self.cfg,**change}, request)
            app.appTransactionId = 'other'
            with self.assertRaises(ValueError): verify_apple(self.cfg, request)
            sign.assert_called_once_with('month', False, 'installation')

if __name__=='__main__':unittest.main()
