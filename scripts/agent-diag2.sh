#!/bin/bash
echo "=== console-ws block in venom-node ==="
sudo sed -n '1,70p' /etc/nginx/sites-enabled/venom-node
echo "=== nginx -T console block ==="
sudo nginx -T 2>/dev/null | grep -n -B3 -A20 "location /console-ws" | head -60
echo "=== nginx -T listen 8080 blocks ==="
sudo nginx -T 2>/dev/null | grep -n -B2 -A8 "listen 8080" | head -40
