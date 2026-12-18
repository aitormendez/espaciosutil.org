"""Comprobar por HTTPS la portada y los recursos de la compilación local, desde web/app."""
from html.parser import HTMLParser
from http.client import HTTPException, HTTPSConnection
import json
from pathlib import Path
import sys
from urllib.parse import urljoin

SAGE = Path("themes/sage/public/build")
VIDEO = Path("plugins/espacio-sutil-blocks/build/video")
MIME = {".css": {"text/css"}, ".js": {"application/javascript", "text/javascript"}}


class Home(HTMLParser):
    def __init__(self, origin):
        super().__init__()
        self.origin = origin
        self.styles = set()
        self.scripts = set()

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == "link" and "stylesheet" in (attrs.get("rel") or "").lower().split():
            self.styles.add(urljoin(self.origin, attrs.get("href") or ""))
        if tag == "script" and attrs.get("src"):
            self.scripts.add(urljoin(self.origin, attrs["src"]))


def download(conn, path, types):
    conn.request("GET", path)
    response = conn.getresponse()
    mime = response.headers.get_content_type()
    if response.status != 200 or mime not in types:
        raise ValueError(f"{path}: HTTP {response.status}, {mime}")
    data = response.read()
    if not data.strip():
        raise ValueError(f"{path}: respuesta vacía")
    return data


def verify(conn, release):
    manifest = json.loads((SAGE / "manifest.json").read_text())
    styles = {manifest["resources/css/app.css"]["file"]}
    entry = manifest["resources/js/app.js"]
    styles.update(entry.get("css", []))
    script = entry["file"]
    origin = f"https://{conn.host}/"
    for path in (f"/?trellis_release={release}", "/"):
        home = Home(origin)
        home.feed(download(conn, path, {"text/html"}).decode())
        for name in styles | {script}:
            url = f"{origin}app/{SAGE}/{name}"
            if url not in (home.scripts if name == script else home.styles):
                raise ValueError(f"{path}: la portada no incluye {url}")

    assets = [SAGE / name for name in sorted(styles)]
    assets.append(SAGE / script)
    assets.extend(SAGE / manifest[key]["file"] for key in entry.get("imports", []))
    assets.extend([VIDEO / "style-index.css", VIDEO / "view.js"])
    for asset in assets:
        data = download(conn, f"/app/{asset}", MIME[asset.suffix])
        if data != asset.read_bytes():
            raise ValueError(f"{asset}: el contenido difiere de la compilación")
    print(f"{origin} versión {release}: portada y {len(assets)} recursos verificados")


if __name__ == "__main__":
    connection = HTTPSConnection(sys.argv[1], timeout=10)
    try:
        verify(connection, sys.argv[2])
    except (OSError, HTTPException, ValueError, KeyError) as error:
        sys.exit(f"Error en {connection.host} tras activar {sys.argv[2]}: {error}")
    finally:
        connection.close()
