#!/bin/bash
echo "=== console-ws block in venom-node ==="
sudo sed -n '1,70p' /etc/nginx/sites-enabled/venom-node
echo "=== nginx -T console block ==="
sudo nginx -T 2>/dev/null | grep -n -B3 -A20 "location /console-ws" | head -60
echo "=== nginx -T listen 8080 blocks ==="
sudo nginx -T 2>/dev/null | grep -n -B2 -A8 "listen 8080" | head -40
echo "=== VPS provisioning tools ==="
for c in qemu-img qemu-nbd qemu-system-x86_64 genisoimage sshpass losetup sfdisk modprobe; do
    printf '%s: %s\n' "$c" "$(command -v "$c" || echo MISSING)"
done
echo "=== nbd devices ==="
ls -l /dev/nbd* 2>/dev/null | head -4 || echo 'no /dev/nbd devices'
echo "=== loop devices ==="
ls -l /dev/loop-control /dev/loop0 2>/dev/null || echo 'no loop devices'
echo "=== helper log tail ==="
sudo tail -40 /var/lib/venom/vps/helper.log 2>/dev/null || echo 'no helper log'
