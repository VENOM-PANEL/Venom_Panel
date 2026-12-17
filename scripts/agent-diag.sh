#!/bin/bash
echo "=== nginx enabled sites ==="
ls -la /etc/nginx/sites-enabled/ 2>&1 | tail -20
echo "=== console-ws locations in enabled configs ==="
sudo grep -n "console-ws\|location /api/vps\|location /" /etc/nginx/sites-enabled/* 2>&1 | head -40
echo "=== local console-ws test ==="
curl -s -o /tmp/c -w 'code=%{http_code}\n' "http://127.0.0.1:8080/console-ws?token=test"; head -c 160 /tmp/c; echo
echo "=== local helper health ==="
curl -s -o /tmp/h -w 'code=%{http_code}\n' "http://127.0.0.1:8080/health"; head -c 160 /tmp/h; echo
