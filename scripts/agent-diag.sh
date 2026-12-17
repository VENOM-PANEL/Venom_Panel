#!/bin/bash
set -e
echo "=== agent.py version/header ==="
grep -n "console-ws" /home/ubuntu/agent.py 2>/dev/null | head -2 || echo "no agent.py in /home/ubuntu"
echo "=== nginx site ==="
grep -n "console-ws\|location /" /etc/nginx/sites-enabled/pterodactyl.conf 2>/dev/null | head -20 || echo "no pterodactyl.conf"
echo "=== nginx -t ==="
sudo nginx -t 2>&1 | tail -5
echo "=== console-ws local test ==="
curl -s -o /tmp/c -w 'code=%{http_code}\n' "http://127.0.0.1:8080/console-ws?token=test"; head -c 160 /tmp/c; echo
echo "=== helper health ==="
curl -s -o /tmp/h -w 'code=%{http_code}\n' "http://127.0.0.1:8080/api/vps/health"; head -c 120 /tmp/h; echo
