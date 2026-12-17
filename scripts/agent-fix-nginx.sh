#!/bin/bash
set -e
# Remove conflicting default site and reload nginx.
if [ -L /etc/nginx/sites-enabled/default ] || [ -f /etc/nginx/sites-enabled/default ]; then
  sudo rm -f /etc/nginx/sites-enabled/default
  echo "removed default site"
fi
sudo nginx -t
sudo systemctl reload nginx
echo "=== test console-ws ==="
curl -s -o /tmp/c -w 'code=%{http_code}\n' "http://127.0.0.1:8080/console-ws?token=test"; head -c 160 /tmp/c; echo
echo "=== test health ==="
curl -s -o /tmp/h -w 'code=%{http_code}\n' "http://127.0.0.1:8080/health"; head -c 160 /tmp/h; echo
