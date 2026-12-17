#!/bin/bash
set -e
echo "=== enabled sites ==="
ls -la /etc/nginx/sites-enabled/
echo "=== who listens on 8080 ==="
sudo grep -Rsn "listen 8080" /etc/nginx/sites-enabled/ /etc/nginx/conf.d/ 2>/dev/null || true
echo "=== removing non-venom-node sites from sites-enabled ==="
for f in /etc/nginx/sites-enabled/*; do
  base=$(basename "$f")
  if [ "$base" != "venom-node" ]; then
    echo "removing $f"
    sudo rm -f "$f"
  fi
done
echo "=== remaining ==="
ls -la /etc/nginx/sites-enabled/
sudo nginx -t
sudo systemctl reload nginx
echo "=== test console-ws (expect 403 from helper, not 401 from Wings) ==="
curl -s -o /tmp/c -w 'code=%{http_code}\n' "http://127.0.0.1:8080/console-ws?token=test"; head -c 200 /tmp/c; echo
echo "=== test health (expect 401 from helper auth, not Wings) ==="
curl -s -o /tmp/h -w 'code=%{http_code}\n' "http://127.0.0.1:8080/health"; head -c 200 /tmp/h; echo
echo "=== test public console-ws ==="
curl -s -o /tmp/c2 -w 'code=%{http_code}\n' "http://$(hostname -I | awk '{print $1}'):8080/console-ws?token=test" 2>/dev/null || true; head -c 120 /tmp/c2 2>/dev/null || true; echo
