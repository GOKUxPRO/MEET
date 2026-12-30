#!/data/data/com.termux/files/usr/bin/bash
cd ~/goku-php

# Wake lock (screen off CPU sleep rokva)
command -v termux-wake-lock >/dev/null && termux-wake-lock

# Cleanup
pkill -9 -f "php-worker/worker.php" 2>/dev/null
pkill -9 -f "node server.js" 2>/dev/null
pkill -9 -f chromium 2>/dev/null
pkill -9 -f "php -S" 2>/dev/null
sleep 2

# Start pure-PHP CDP worker
nohup env WORKER_PORT=8090 php php-worker/worker.php > worker.log 2>&1 &

# Start PHP web server (4 workers — mobile-friendly)
nohup env PHP_CLI_SERVER_WORKERS=4 php -S 0.0.0.0:8080 -t public public/router.php > php.log 2>&1 &
sleep 3

echo "── Processes ──"
pgrep -fa "php-worker/worker.php|php -S"
echo ""
echo "── Health ──"
curl -s http://127.0.0.1:8090/api/status | head -c 100; echo ""
curl -s http://127.0.0.1:8080/api/license/status | head -c 100; echo ""
echo ""
echo "── Memory ──"
free -m | head -2
