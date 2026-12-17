#!/bin/bash
set -e
F=/etc/nginx/sites-enabled/venom-node
if [ ! -f "$F" ]; then echo "venom-node nginx config missing"; exit 1; fi
echo "=== before ==="
sudo grep -n "listen " "$F" | head -5
sudo sed -i 's/listen 8081;/listen 8080;/g; s/listen \[::\]:8081;/listen [::]:8080;/g' "$F"
echo "=== after ==="
sudo grep -n "listen " "$F" | head -5
sudo nginx -t
sudo systemctl reload nginx
echo "=== test console-ws (expect 403) ==="
curl -s -o /tmp/c -w 'code=%{http_code}\n' "http://127.0.0.1:8080/console-ws?token=test"; head -c 160 /tmp/c; echo
echo "=== test health ==="
curl -s -o /tmp/h -w 'code=%{http_code}\n' "http://127.0.0.1:8080/api/vps/health"; head -c 160 /tmp/h; echo
