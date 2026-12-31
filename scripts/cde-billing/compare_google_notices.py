"""Compare two private, time-limited exports for a controlled Google sandbox purchase."""
import argparse
import json
import re
import stat
from pathlib import Path


def read_events(path, environment, start, end):
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_mode & 0o077 or info.st_size > 1024 * 1024:
        raise ValueError("private_file")
    events = {}
    with path.open(encoding="utf-8") as lines:
        for line in lines:
            row = json.loads(line)
            if not isinstance(row, dict) or set(row) != {"utc", "environment", "fingerprint", "result"}:
                raise ValueError("format")
            key = row["fingerprint"]
            if (row["environment"] != environment or type(row["utc"]) is not int
                    or not isinstance(key, str) or not re.fullmatch("[a-f0-9]{64}", key)
                    or row["result"] not in ("other_environment", "persisted")):
                raise ValueError("event")
            if start <= row["utc"] <= end:
                events.setdefault(key, set()).add(row["result"])
    return events


def compare(sandbox, production, start, end):
    if start <= 0 or not 0 <= end - start <= 3600:
        raise ValueError("window")
    a = read_events(sandbox, "sandbox", start, end)
    b = read_events(production, "production", start, end)
    if any(len(values) != 1 for values in [*a.values(), *b.values()]):
        raise ValueError("contradiction")
    common = a.keys() & b.keys()
    if any(a[key] == b[key] for key in common):
        raise ValueError("contradiction")
    applied = {key for key, result in a.items() if result == {"persisted"}}
    return len(applied & common), len(applied - common)


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("sandbox", type=Path)
    parser.add_argument("production", type=Path)
    parser.add_argument("start", type=int, help="Inicio del ensayo, segundos Unix")
    parser.add_argument("end", type=int, help="Fin de la ventana, segundos Unix")
    try:
        matched, missing = compare(**vars(parser.parse_args()))
    except (OSError, ValueError, RecursionError):
        parser.exit(2, "Evidencia inválida o contradictoria. Revisar los dos destinos.\n")
    print(f"Avisos de pruebas guardados en staging y descartados en producción: {matched}. Sin pareja: {missing}.")
    raise SystemExit(0 if matched and not missing else 1)
