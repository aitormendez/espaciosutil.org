"""Ajustar únicamente los recursos públicos de la nueva versión, desde web/app."""
import grp
import json
import os
from pathlib import Path
import stat
import sys

SAGE = Path("themes/sage/public/build")
BLOCKS = Path("plugins/espacio-sutil-blocks/build")
STATIC = {".css", ".js", ".svg", ".png", ".jpg", ".jpeg", ".gif", ".webp", ".avif",
          ".woff", ".woff2", ".ttf", ".otf", ".ico", ".mp4", ".webm"}


def normalize(group):
    gid = grp.getgrnam(group).gr_gid
    changed = 0
    for root in (SAGE, BLOCKS):
        if root.resolve() != Path.cwd() / root or not root.is_dir():
            raise ValueError(f"Directorio ausente o enlazado: {root}")
        for path in [root, *root.rglob("*")]:
            info = path.lstat()
            if stat.S_ISDIR(info.st_mode):
                mode = 0o750
            elif stat.S_ISREG(info.st_mode):
                if path.suffix.lower() not in STATIC:
                    continue
                mode = 0o640
            else:
                raise ValueError(f"Enlace o archivo especial en la compilación: {path}")
            if info.st_gid != gid or stat.S_IMODE(info.st_mode) != mode:
                if info.st_gid != gid:
                    os.chown(path, -1, gid)
                path.chmod(mode)
                changed += 1
    manifest = json.loads((SAGE / "manifest.json").read_text())
    required = [BLOCKS / "video/style-index.css", BLOCKS / "video/view.js"]
    entry = manifest["resources/js/app.js"]
    required.extend(SAGE / name for name in entry.get("css", []))
    for key in ("resources/css/app.css", "resources/js/app.js", *entry.get("imports", [])):
        required.append(SAGE / manifest[key]["file"])
    for path in required:
        if not path.is_file() or not path.stat().st_size:
            raise ValueError(f"Archivo ausente o vacío: {path}")
    return changed


if __name__ == "__main__":
    count = normalize(sys.argv[1])
    print(f"changed: {count}" if count else "ok")
