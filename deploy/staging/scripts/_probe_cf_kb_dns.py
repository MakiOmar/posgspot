#!/usr/bin/env python3
"""Check/create Cloudflare DNS for kb.gamesspoteg.com. Prints no secrets."""
from __future__ import annotations

import json
import sys
import urllib.error
import urllib.request
from pathlib import Path

SECRETS = Path(__file__).resolve().parents[1] / ".vps-secrets.env"
ZONE_NAME = "gamesspoteg.com"
RECORD_NAME = "kb.gamesspoteg.com"
VPS_IP = "82.29.178.160"


def load_secrets(path: Path) -> dict[str, str]:
    out: dict[str, str] = {}
    for line in path.read_text(encoding="utf-8").splitlines():
        line = line.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        k, v = line.split("=", 1)
        out[k.strip()] = v.strip().strip('"').strip("'")
    return out


def cf(token: str, method: str, url: str, body: dict | None = None) -> dict:
    data = None if body is None else json.dumps(body).encode()
    req = urllib.request.Request(
        url,
        data=data,
        method=method,
        headers={
            "Authorization": f"Bearer {token}",
            "Content-Type": "application/json",
        },
    )
    try:
        with urllib.request.urlopen(req) as resp:
            return json.load(resp)
    except urllib.error.HTTPError as e:
        err = e.read().decode("utf-8", "replace")
        raise RuntimeError(f"CF {method} {url} -> {e.code}: {err[:500]}") from e


def main() -> int:
    create = "--create" in sys.argv
    secrets = load_secrets(SECRETS)
    token = secrets.get("CF_DNS_API_TOKEN")
    if not token:
        print("CF_DNS_API_TOKEN missing", file=sys.stderr)
        return 1

    zones = cf(token, "GET", f"https://api.cloudflare.com/client/v4/zones?name={ZONE_NAME}")
    if not zones.get("result"):
        print("zone not found", zones)
        return 1
    zone_id = zones["result"][0]["id"]
    print("zone_ok", zone_id[:8] + "…")

    recs = cf(
        token,
        "GET",
        f"https://api.cloudflare.com/client/v4/zones/{zone_id}/dns_records?name={RECORD_NAME}",
    )
    existing = recs.get("result") or []
    print(
        "kb_records",
        [(r.get("type"), r.get("content"), r.get("proxied"), r.get("id", "")[:8]) for r in existing],
    )

    if not create:
        return 0

    if existing:
        print("skip create: already exists")
        return 0

    created = cf(
        token,
        "POST",
        f"https://api.cloudflare.com/client/v4/zones/{zone_id}/dns_records",
        {
            "type": "A",
            "name": "kb",
            "content": VPS_IP,
            "ttl": 1,
            "proxied": True,
        },
    )
    print("created", created.get("success"), created.get("result", {}).get("id", "")[:8])
    return 0 if created.get("success") else 1


if __name__ == "__main__":
    raise SystemExit(main())
