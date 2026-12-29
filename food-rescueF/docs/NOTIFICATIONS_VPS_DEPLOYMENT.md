# IKRAM Platform — Real-Time Notification System Production Deployment Guide (VPS)

This guide documents how to deploy and operate the IKRAM real-time and persistent notification stack (**Laravel 11 + Laravel Reverb + Laravel Echo + Queues + Scheduler**) on a Linux VPS (Ubuntu/Debian + Nginx + Supervisor + MySQL) with **zero dependency on paid third-party WebSocket providers**.

---

## 1. Required Environment Variables

Configure the following variables in `/var/www/ikram/.env` (replace all placeholders with cryptographically random values — **never commit real credentials or secrets**):

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://ikram.example.com

# Persistent database queue + real-time Reverb broadcasting
BROADCAST_CONNECTION=reverb
BROADCAST_DRIVER=reverb
QUEUE_CONNECTION=database

# Laravel Reverb Server (generate strong random values via `openssl rand -hex 24`)
REVERB_APP_ID=ikram-prod-app
REVERB_APP_KEY=<generate-public-reverb-key>
REVERB_APP_SECRET=<generate-private-reverb-secret>

# Public endpoint seen by browsers (through Nginx TLS/WSS reverse proxy)
REVERB_HOST=ikram.example.com
REVERB_PORT=443
REVERB_SCHEME=https

# Internal bind address for the local Reverb process (never expose port 8080 publicly)
REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=8080

# Restrict WebSocket origins strictly to your production hostname(s) (bare hostnames without scheme/port)
REVERB_ALLOWED_ORIGINS=ikram.example.com
REVERB_APP_MAX_CONNECTIONS=500
REVERB_SCALING_ENABLED=false

# Public Vite frontend variables (compiled into React bundle — NEVER include REVERB_APP_SECRET)
VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"
VITE_REVERB_HOST="${REVERB_HOST}"
VITE_REVERB_PORT="${REVERB_PORT}"
VITE_REVERB_SCHEME="${REVERB_SCHEME}"

# Notification operational monitoring thresholds
DONATION_NEAR_EXPIRATION_HOURS=24
VOLUNTEER_ACCEPTANCE_DEADLINE_MINUTES=30
DUAL_CONFIRMATION_DELAY_MINUTES=30
STUCK_DELIVERY_MINUTES=90
OTP_FAILURE_ALERT_THRESHOLD=3
NOTIFICATIONS_QUEUE=notifications
NOTIFICATIONS_BROADCAST_ENABLED=true
```

> **Security Note:** Only `VITE_REVERB_APP_KEY`, `VITE_REVERB_HOST`, `VITE_REVERB_PORT`, and `VITE_REVERB_SCHEME` are embedded in the React bundle. `REVERB_APP_SECRET` stays strictly on the backend server.

---

## 2. Reverb Installation & Configuration

Dependencies are declared in `composer.json` (`laravel/reverb: 1.13.*`) and `package.json` (`laravel-echo`, `pusher-js`).

On the VPS during deployment:

```bash
cd /var/www/ikram
composer install --no-dev --optimize-autoloader
php artisan migrate --force
npm ci
npm run build
```

Verify configuration files in place:
- `config/broadcasting.php` (`reverb` connection configured with `REVERB_*`)
- `config/reverb.php` (`accept_client_events_from => 'members'`, `allowed_origins`, `scaling.enabled => false`)
- `config/queue.php` (`database` connection with `'after_commit' => true`)
- `config/notifications.php` (configurable operational thresholds)
- `routes/channels.php` (private channel `App.Models.User.{id}` verifying `(int) $user->id === (int) $id && !$user->is_deleted && !$user->trashed()`)
- `bootstrap/app.php` (Sanctum-authenticated `/api/broadcasting/auth` endpoint)

> **Security Upgrade Roadmap:** Laravel 11 caps `laravel/reverb` at `v1.13.x`. Config mitigations (`accept_client_events_from => 'members'`, single-node `scaling.enabled => false`, `allowed_origins`, and Nginx connection rate limits below) are applied in `config/reverb.php`. When upgrading the platform to **Laravel 12+**, upgrade `laravel/reverb` to `^1.14` and remove the 4 scoped `audit.ignore` entries in `composer.json`.

---

## 3. Laravel Echo Frontend Configuration

The React frontend initializes Echo in `resources/js/lib/echo.js` and subscribes inside `resources/js/context/NotificationContext.jsx`:
- Uses `broadcaster: "reverb"` over `wss` in production (`forceTLS: true`).
- Authenticates private channels via `POST /api/broadcasting/auth` with `Authorization: Bearer <sanctum-token>`.
- Subscribes exclusively to `Echo.private('App.Models.User.' + user.id).notification(...)`.
- Automatically reconnects on network interruption and refreshes unread notifications from MySQL on reconnect, window focus, and browser `online` events.
- **Remember:** Because `VITE_REVERB_*` values are baked in at build time, always run `npm run build` **after** updating `.env` on the VPS.

---

## 4. HTTPS / WSS Configuration

1. Obtain a TLS certificate with Let's Encrypt / Certbot:
   ```bash
   sudo certbot --nginx -d ikram.example.com
   ```
2. Terminate TLS (`https://` and `wss://`) at Nginx on port `443`.
3. Keep Reverb listening only on `127.0.0.1:8080` behind Nginx (block port `8080` in `ufw`/firewall so clients must connect through TLS + Nginx rate limiting).
4. Set `REVERB_SCHEME=https` and `REVERB_PORT=443` in `.env` so both Laravel's backend broadcaster and Echo connect over encrypted HTTPS/WSS.
   - *(Optional internal optimization: if Nginx proxies `/app` to `127.0.0.1:8080` and Laravel broadcasts locally to Reverb on `127.0.0.1:8080`, you may set `REVERB_HOST=127.0.0.1`, `REVERB_PORT=8080`, `REVERB_SCHEME=http` for internal PHP→Reverb traffic while setting `VITE_REVERB_HOST=ikram.example.com`, `VITE_REVERB_PORT=443`, `VITE_REVERB_SCHEME=https` for browser clients.)*

---

## 5. Nginx WebSocket Reverse Proxy Configuration

Example `/etc/nginx/sites-available/ikram.conf`:

```nginx
# Connection limiting zones (mitigates unauthenticated WebSocket flooding)
limit_conn_zone $binary_remote_addr zone=ws_conn_limit:10m;
limit_req_zone $binary_remote_addr zone=ws_req_limit:10m rate=10r/s;

map $http_upgrade $connection_upgrade {
    default upgrade;
    ''      close;
}

server {
    listen 80;
    server_name ikram.example.com;
    return 301 https://$host$request_uri;
}

server {
    listen 443 ssl http2;
    server_name ikram.example.com;

    root /var/www/ikram/public;
    index index.php;

    ssl_certificate     /etc/letsencrypt/live/ikram.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/ikram.example.com/privkey.pem;

    # Laravel Reverb WebSocket endpoint (/app/*)
    location /app {
        limit_conn ws_conn_limit 20;
        limit_req  zone=ws_req_limit burst=20 nodelay;

        proxy_http_version 1.1;
        proxy_set_header Host $http_host;
        proxy_set_header Scheme $scheme;
        proxy_set_header SERVER_PORT $server_port;
        proxy_set_header REMOTE_ADDR $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $connection_upgrade;

        proxy_read_timeout 60s;
        proxy_send_timeout 60s;
        proxy_pass http://127.0.0.1:8080;
    }

    # Internal Reverb HTTP API (restrict to localhost only!)
    location /apps {
        allow 127.0.0.1;
        deny all;
        proxy_http_version 1.1;
        proxy_set_header Host $http_host;
        proxy_pass http://127.0.0.1:8080;
    }

    # Laravel SPA & REST API (including /api/broadcasting/auth)
    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
```

Test and reload Nginx:
```bash
sudo nginx -t && sudo systemctl reload nginx
```

---

## 6. Persistent Reverb Process Configuration (Supervisor)

Create `/etc/supervisor/conf.d/ikram-reverb.conf`:

```ini
[program:ikram-reverb]
process_name=%(program_name)s
command=php /var/www/ikram/artisan reverb:start --host=127.0.0.1 --port=8080
directory=/var/www/ikram
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=www-data
minfds=10000
redirect_stderr=true
stdout_logfile=/var/www/ikram/storage/logs/reverb.log
stdout_logfile_maxbytes=10MB
stdout_logfile_backups=5
stopwaitsecs=30
```

> Ensure `minfds=10000` (and `LimitNOFILE=10000` in Supervisor's systemd unit if handling high concurrent WebSocket connections).

---

## 7. Queue Worker Configuration (Supervisor)

Create `/etc/supervisor/conf.d/ikram-worker.conf` to process the dedicated `notifications` queue (with fallback to `default`):

```ini
[program:ikram-worker]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/ikram/artisan queue:work database --queue=notifications,default --sleep=1 --tries=3 --backoff=10,60,180 --max-time=3600 --timeout=60
directory=/var/www/ikram
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=www-data
numprocs=2
redirect_stderr=true
stdout_logfile=/var/www/ikram/storage/logs/worker.log
stdout_logfile_maxbytes=10MB
stdout_logfile_backups=5
stopwaitsecs=60
```

Activate both Supervisor services:
```bash
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl start ikram-reverb:* ikram-worker:*
sudo supervisorctl status
```

---

## 8. Laravel Scheduler Configuration (Cron)

Add a single cron entry for the `www-data` user (`sudo crontab -u www-data -e`):

```cron
* * * * * cd /var/www/ikram && php artisan schedule:run >> /dev/null 2>&1
```

Scheduled tasks executed automatically (`routes/console.php`):
- `donations:monitor-expiration` — every minute (`withoutOverlapping`): near-expiration and expired donation alerts to admins, donors, and affected beneficiaries/volunteers.
- `notifications:monitor-operations` — every minute (`withoutOverlapping`): overdue urgent requests, expired volunteer acceptance deadlines, delayed dual-confirmations, and stuck delivery alerts (all deduplicated via `notification_events`).
- `matching:process-urgent` — every 5 minutes (`withoutOverlapping`): conditional urgent request auto-approval with notifications to beneficiary, donor, and administrators.

---

## 9. Post-Deployment Cache & Restart Commands

Run after every release or `.env` change:

```bash
cd /var/www/ikram
php artisan migrate --force
php artisan config:clear
php artisan route:clear
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan queue:restart
sudo supervisorctl restart ikram-reverb:*
```

---

## 10. Verifying Real-Time Notifications in Production

1. **Check daemons and scheduler**:
   ```bash
   sudo supervisorctl status
   php artisan schedule:list
   php artisan queue:failed
   ```
2. **Verify WebSocket & private channel handshake in browser DevTools**:
   - Sign in as a Beneficiary in Tab 1 (e.g., `/browse`).
   - Open DevTools → **Network → WS**: confirm `wss://ikram.example.com/app/<REVERB_APP_KEY>` stays open with HTTP `101 Switching Protocols`.
   - Open DevTools → **Network → Fetch/XHR**: confirm `POST /api/broadcasting/auth` for `private-App.Models.User.<id>` returns `200 OK` with `{"auth": "..."}`.
   - Confirm the Notification Bell dropdown displays the green **Live / مباشر** indicator.
3. **Verify end-to-end live push without page refresh**:
   - In Tab 2 (signed in as Admin or Donor), approve the beneficiary's pending request.
   - Observe Tab 1: the notification bell badge increments immediately, a toast appears, and the notification is inserted at the top of the dropdown and `/notifications` history page with zero page refresh.
4. **Verify channel isolation**:
   - Attempt `POST /api/broadcasting/auth` with another user's channel `private-App.Models.User.<other_id>` using Tab 1's Bearer token → must return `403 Forbidden`.
5. **Verify offline recovery**:
   - Close Tab 1, trigger an event for that user, sign back in → unread badge and notification history retrieve the persisted record from MySQL.
