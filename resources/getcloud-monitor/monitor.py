# getcloud-monitor v1
# Resource usage of one service: only the containers named *SUFFIX and the volumes named PREFIX*.
# Samples CPU and memory every 15 s and volume sizes every 15 min into SQLite, and serves the
# dashboard under BASE_PATH. Access needs a short-lived link signed by GetCloud with TOKEN.
import calendar, hashlib, hmac, json, os, socket, sqlite3, threading, time
from http.client import HTTPConnection
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, quote, urlsplit

SUFFIX = os.environ.get("SUFFIX", "")
SELF = os.environ.get("SELF", "")
PREFIX = os.environ.get("VOLUME_PREFIX", "")
TOKEN = os.environ.get("TOKEN", "")
BASE = "/" + os.environ.get("BASE_PATH", "/_recursos").strip("/")
RETIRE = {n for n in os.environ.get("RETIRE", "").split(",") if n}
RETIRE_VOLUMES = [n for n in os.environ.get("RETIRE_VOLUMES", "").split(",") if n]
DB = "/data/monitor.db"
SOCK = "/var/run/docker.sock"
SAMPLE_EVERY = 15
VOLUME_EVERY = 900
KEEP = 8 * 86400
COOKIE = "getcloud_resources"
SESSION = 12 * 3600
RANGES = {"1h": (3600, 60), "24h": (86400, 1800), "7d": (604800, 10800)}
INDEX = __INDEX_HTML__

details = {}
details_lock = threading.Lock()


class UnixHTTP(HTTPConnection):
    def __init__(self):
        super().__init__("localhost")

    def connect(self):
        self.sock = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        self.sock.settimeout(60)
        self.sock.connect(SOCK)


def docker(method, path):
    conn = UnixHTTP()
    try:
        conn.request(method, path)
        resp = conn.getresponse()
        body = resp.read()
    finally:
        conn.close()
    if resp.status >= 300 or not body:
        return resp.status, None
    try:
        return resp.status, json.loads(body)
    except ValueError:
        return resp.status, None


def database():
    conn = sqlite3.connect(DB, timeout=30)
    conn.execute("PRAGMA journal_mode=WAL")
    return conn


def setup():
    os.makedirs(os.path.dirname(DB), exist_ok=True)
    conn = database()
    conn.execute("CREATE TABLE IF NOT EXISTS samples (ts INTEGER NOT NULL, name TEXT NOT NULL, cpu REAL NOT NULL, mem INTEGER NOT NULL)")
    conn.execute("CREATE INDEX IF NOT EXISTS samples_ts ON samples (ts)")
    conn.execute("CREATE TABLE IF NOT EXISTS volumes (ts INTEGER NOT NULL, name TEXT NOT NULL, size INTEGER NOT NULL)")
    conn.execute("CREATE INDEX IF NOT EXISTS volumes_ts ON volumes (ts)")
    conn.commit()
    conn.close()


def retire():
    try:
        _status, items = docker("GET", "/containers/json?all=1")
        for item in items or []:
            names = [n.lstrip("/") for n in item.get("Names") or []]
            if any(n in RETIRE for n in names) and item.get("Id"):
                docker("POST", "/containers/" + item["Id"] + "/stop?t=2")
                docker("DELETE", "/containers/" + item["Id"] + "?force=1")
        for name in RETIRE_VOLUMES:
            docker("DELETE", "/volumes/" + quote(name, safe=""))
    except Exception:
        pass


def short(name):
    return name[: -len(SUFFIX)] if SUFFIX and name.endswith(SUFFIX) else name


def members():
    _status, items = docker("GET", "/containers/json?all=1")
    found = []
    for item in items or []:
        names = [n.lstrip("/") for n in item.get("Names") or []]
        name = next((n for n in names if SUFFIX and n.endswith(SUFFIX)), None)
        if name and name != SELF and item.get("Id"):
            found.append((item["Id"], name, item.get("State") or ""))
    return found


def cpu_cores(stats):
    cpu = stats.get("cpu_stats") or {}
    pre = stats.get("precpu_stats") or {}
    used = (cpu.get("cpu_usage") or {}).get("total_usage", 0) - (pre.get("cpu_usage") or {}).get("total_usage", 0)
    system = (cpu.get("system_cpu_usage") or 0) - (pre.get("system_cpu_usage") or 0)
    count = cpu.get("online_cpus") or len((cpu.get("cpu_usage") or {}).get("percpu_usage") or []) or 1
    if used <= 0 or system <= 0:
        return 0.0
    return used / system * count


def memory_bytes(stats):
    memory = stats.get("memory_stats") or {}
    extra = memory.get("stats") or {}
    cache = extra.get("inactive_file", extra.get("total_inactive_file", 0)) or 0
    return max(0, int((memory.get("usage") or 0) - cache))


def epoch(value):
    try:
        return calendar.timegm(time.strptime((value or "")[:19], "%Y-%m-%dT%H:%M:%S"))
    except ValueError:
        return None


def inspect(cid, name, state):
    _status, data = docker("GET", "/containers/" + cid + "/json")
    data = data or {}
    run = data.get("State") or {}
    started = epoch(run.get("StartedAt"))
    return {
        "name": short(name),
        "image": (data.get("Config") or {}).get("Image") or "",
        "status": run.get("Status") or state,
        "health": (run.get("Health") or {}).get("Status") or "",
        "started": started if started and started > 0 else None,
        "restarts": int(data.get("RestartCount") or 0),
    }


def sample_loop():
    rounds = 0
    while True:
        began = time.time()
        try:
            found = members()
            rows = []
            fresh = {}
            for cid, name, state in found:
                if rounds % 4 == 0 or short(name) not in details:
                    fresh[short(name)] = inspect(cid, name, state)
                if state != "running":
                    continue
                _status, stats = docker("GET", "/containers/" + cid + "/stats?stream=false")
                if stats:
                    rows.append((int(time.time()), short(name), round(cpu_cores(stats), 4), memory_bytes(stats)))
            with details_lock:
                present = {short(n) for _cid, n, _s in found}
                for key in list(details):
                    if key not in present:
                        details.pop(key)
                for key, value in fresh.items():
                    details[key] = value
                for _cid, name, state in found:
                    if short(name) in details:
                        details[short(name)]["status"] = state
            if rows:
                conn = database()
                conn.executemany("INSERT INTO samples VALUES (?, ?, ?, ?)", rows)
                if rounds % 240 == 0:
                    edge = int(time.time()) - KEEP
                    conn.execute("DELETE FROM samples WHERE ts < ?", (edge,))
                    conn.execute("DELETE FROM volumes WHERE ts < ?", (edge,))
                conn.commit()
                conn.close()
        except Exception:
            pass
        rounds += 1
        time.sleep(max(1, SAMPLE_EVERY - (time.time() - began)))


def volume_loop():
    while True:
        try:
            _status, data = docker("GET", "/system/df?type=volume")
            rows = []
            now = int(time.time())
            for volume in (data or {}).get("Volumes") or []:
                name = volume.get("Name") or ""
                size = (volume.get("UsageData") or {}).get("Size", -1)
                if PREFIX and name.startswith(PREFIX) and isinstance(size, int) and size >= 0:
                    rows.append((now, name[len(PREFIX):], size))
            if rows:
                conn = database()
                conn.executemany("INSERT INTO volumes VALUES (?, ?, ?)", rows)
                conn.commit()
                conn.close()
        except Exception:
            pass
        time.sleep(VOLUME_EVERY)


def report(window):
    span, step = RANGES.get(window, RANGES["24h"])
    now = int(time.time())
    start = now - span
    count = span // step
    times = [start + step * (i + 1) for i in range(count)]
    conn = database()
    series = {}
    for name, bucket, cpu_avg, cpu_max, mem_avg, mem_max in conn.execute(
        "SELECT name, (ts - ?) / ?, AVG(cpu), MAX(cpu), AVG(mem), MAX(mem) FROM samples WHERE ts > ? GROUP BY name, (ts - ?) / ?",
        (start, step, start, start, step),
    ):
        row = series.setdefault(name, {"cpu": [None] * count, "mem": [None] * count, "cpu_peak": 0.0, "mem_peak": 0})
        index = min(count - 1, int(bucket))
        row["cpu"][index] = round(cpu_avg, 4)
        row["mem"][index] = int(mem_avg)
        row["cpu_peak"] = max(row["cpu_peak"], cpu_max)
        row["mem_peak"] = max(row["mem_peak"], int(mem_max))
    latest = {}
    for name, cpu, mem in conn.execute("SELECT name, cpu, mem FROM samples WHERE ts > ? ORDER BY ts", (now - 60,)):
        latest[name] = {"cpu": cpu, "mem": mem}
    volumes = {}
    for name, bucket, size in conn.execute(
        "SELECT name, (ts - ?) / ?, MAX(size) FROM volumes WHERE ts > ? GROUP BY name, (ts - ?) / ?",
        (start, step, start, start, step),
    ):
        volumes.setdefault(name, [None] * count)[min(count - 1, int(bucket))] = size
    current = {}
    for name, size in conn.execute("SELECT name, size FROM volumes WHERE ts = (SELECT MAX(ts) FROM volumes)"):
        current[name] = size
    conn.close()

    with details_lock:
        known = {k: dict(v) for k, v in details.items()}
    names = sorted(set(known) | set(series))
    containers = []
    markers = []
    for name in names:
        info = known.get(name, {"name": name, "image": "", "status": "unknown", "health": "", "started": None, "restarts": 0})
        row = series.get(name, {"cpu": [None] * count, "mem": [None] * count, "cpu_peak": 0.0, "mem_peak": 0})
        running = info.get("status") == "running"
        info.update(row)
        info["now"] = latest.get(name) if running else None
        containers.append(info)
        if info.get("started") and info["started"] > start:
            markers.append({"name": name, "ts": info["started"]})
    disks = []
    for name in sorted(set(volumes) | set(current)):
        points = volumes.get(name, [None] * count)
        known_points = [p for p in points if p is not None]
        disks.append({
            "name": name,
            "now": current.get(name, known_points[-1] if known_points else None),
            "growth": (known_points[-1] - known_points[0]) if len(known_points) > 1 else 0,
            "series": points,
        })
    return {"range": window if window in RANGES else "24h", "step": step, "times": times, "updated": now,
            "containers": containers, "volumes": disks, "markers": markers}


def signed(payload):
    return payload + "." + hmac.new(TOKEN.encode(), payload.encode(), hashlib.sha256).hexdigest()


def valid(value, kind):
    if not TOKEN or not value or value.count(".") != 2:
        return False
    payload, _sep, mac = value.rpartition(".")
    expected = hmac.new(TOKEN.encode(), payload.encode(), hashlib.sha256).hexdigest()
    if not hmac.compare_digest(mac, expected):
        return False
    prefix, _sep, expires = payload.partition(".")
    return prefix == kind and expires.isdigit() and int(expires) > time.time()


DENIED = (
    "<!doctype html><html lang=\"es\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">"
    "<title>Recursos</title></head><body style=\"margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;"
    "background:#0B1220;color:#F8FAFC;font-family:system-ui,sans-serif\"><div style=\"max-width:420px;padding:32px;text-align:center\">"
    "<h1 style=\"font-size:20px;margin:0 0 8px\">Abre los recursos desde GetCloud</h1>"
    "<p style=\"color:#b6c2db;margin:0\">Por seguridad este panel solo se abre con el botón Recursos de tu servicio en GetCloud.</p>"
    "</div></body></html>"
)


class Handler(BaseHTTPRequestHandler):
    server_version = "getcloud-monitor"
    sys_version = ""

    def log_message(self, *args):
        pass

    def send(self, status, body, ctype, extra=None):
        data = body.encode() if isinstance(body, str) else body
        self.send_response(status)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(data)))
        self.send_header("Cache-Control", "no-store")
        self.send_header("Referrer-Policy", "no-referrer")
        self.send_header("X-Content-Type-Options", "nosniff")
        self.send_header("X-Frame-Options", "DENY")
        for key, value in (extra or {}).items():
            self.send_header(key, value)
        self.end_headers()
        self.wfile.write(data)

    def session(self):
        for part in (self.headers.get("Cookie") or "").split(";"):
            key, _sep, value = part.strip().partition("=")
            if key == COOKIE and valid(value, "session"):
                return True
        return False

    def do_GET(self):
        url = urlsplit(self.path)
        path = url.path
        if path == BASE:
            return self.send(308, "", "text/plain", {"Location": BASE + "/"})
        if path.startswith(BASE + "/"):
            path = path[len(BASE):]
        if path == "/health":
            return self.send(200, "ok", "text/plain")
        query = parse_qs(url.query)
        if path == "/":
            ticket = (query.get("t") or [""])[0]
            if valid(ticket, "open"):
                cookie = COOKIE + "=" + signed("session." + str(int(time.time()) + SESSION))
                cookie += "; Path=" + BASE + "; Max-Age=" + str(SESSION) + "; HttpOnly; Secure; SameSite=Lax"
                return self.send(303, "", "text/plain", {"Location": BASE + "/", "Set-Cookie": cookie})
            if self.session():
                return self.send(200, INDEX, "text/html; charset=utf-8")
            return self.send(401, DENIED, "text/html; charset=utf-8")
        if path == "/api/data":
            if not self.session():
                return self.send(401, "{\"error\":\"unauthorized\"}", "application/json")
            window = (query.get("range") or ["24h"])[0]
            return self.send(200, json.dumps(report(window), separators=(",", ":")), "application/json")
        return self.send(404, "", "text/plain")


def main():
    setup()
    retire()
    threading.Thread(target=sample_loop, daemon=True).start()
    threading.Thread(target=volume_loop, daemon=True).start()
    ThreadingHTTPServer(("0.0.0.0", 8090), Handler).serve_forever()


main()
