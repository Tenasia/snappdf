# Running the PDF service on a plain host (no Docker)

Used on the assessment-apps server (Ubuntu 24.04, nginx, PHP 8.3). The apps call the API locally at `http://127.0.0.1:8096/api/pdf`. `pdf.misquillaci.com` serves only the staff form.

## Install (as root)
```bash
useradd --system --home-dir /var/lib/snappdf --shell /usr/sbin/nologin snappdf
apt-get install -y fonts-liberation fonts-noto-color-emoji ./google-chrome-stable_current_amd64.deb   # .deb from dl.google.com
git clone https://github.com/Tenasia/snappdf.git /opt/snappdf/src
cp /opt/snappdf/src/demo/host/deploy.sh /opt/snappdf/deploy.sh
install -d -m 700 /etc/snappdf && install -m 600 /dev/null /etc/snappdf/snappdf.env   # then add DEMO_* and PDF_API_TOKENS
cp /opt/snappdf/src/demo/host/snappdf.service /etc/systemd/system/
cp /opt/snappdf/src/demo/host/nginx-local.conf /etc/nginx/sites-available/snappdf-local
cp /opt/snappdf/src/demo/host/nginx-public.conf /etc/nginx/sites-available/pdf.misquillaci.com
ln -s ../sites-available/snappdf-local ../sites-available/pdf.misquillaci.com /etc/nginx/sites-enabled/
/opt/snappdf/deploy.sh --force && systemctl enable snappdf && nginx -t && systemctl reload nginx
echo '*/5 * * * * root flock -n /tmp/snappdf-deploy.lock /opt/snappdf/deploy.sh >> /var/log/snappdf-deploy.log 2>&1' > /etc/cron.d/snappdf-deploy
certbot --nginx -d pdf.misquillaci.com   # after DNS points at this server
```

## How it is isolated
- `firewall.sh` (run by the unit as root on start/stop): the `snappdf` user may only open loopback port 8095, the service's own `/_doc` endpoint that Chrome loads. Internet access, the host's public IP, and MySQL or other local services are all rejected.
- The unit also sets `IPAddressDeny=any` / `IPAddressAllow=localhost`, `ProtectSystem=strict`, a private `/tmp`, and caps on CPU, memory and processes.
- In the app: a dead proxy for all page requests, and `Content-Security-Policy: script-src 'none'` on every rendered document.
- nginx connects from `127.0.0.2`, because the app treats requests from `127.0.0.1` as Chrome's own.
