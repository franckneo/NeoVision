#!/opt/supervision/venv/bin/python
import json
import subprocess
import os
import re
import time
import tempfile
import shutil
import sys
sys.path.insert(0, "/opt/supervision")
from lib.crypto import decrypt_password
from datetime import datetime, timezone
from concurrent.futures import ThreadPoolExecutor
INPUT_FILE = "/opt/supervision/data/others.json"
OUTPUT_FILE = "/opt/supervision/data/network_others.json"
STATE_FILE = "/opt/supervision/data/network_others_state.json"
def utc_now_iso():
    return datetime.now(timezone.utc).isoformat()
def ping_once(ip):
    try:
        res = subprocess.run(["ping", "-c", "1", "-W", "2", ip], stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, timeout=5, env={**os.environ, "LC_ALL": "C"})
        if res.returncode == 0:
            match = re.search(r"time[=<]([\d.]+)", res.stdout)
            latency = float(match.group(1)) if match else 0.0
            return "up", round(latency, 1)
        return "down", None
    except Exception:
        return "down", None
def ping_ip_with_retry(ip, retry_delay_sec=2):
    status, latency = ping_once(ip)
    if status == "up":
        return status, latency
    time.sleep(retry_delay_sec)
    return ping_once(ip)
def get_snmp_once(device):
    tmpdir = None
    try:
        ver = str(device.get("snmp_version", "1"))
        env = {**os.environ, "LC_ALL": "C"}
        if ver == "3":
            user = str(device.get("username", "")).strip()
            if not user:
                return "down", None
            auth_pwd = decrypt_password(str(device.get("auth_password", ""))) or ""
            priv_pwd = decrypt_password(str(device.get("privacy_password", ""))) or ""
            level = "authPriv" if (auth_pwd and priv_pwd) else ("authNoPriv" if auth_pwd else "noAuthNoPriv")
            def q(v):
                return '"' + str(v).replace("\\", "\\\\").replace('"', '\\"') + '"'
            lines = ["defVersion 3", "defSecurityName " + q(user), "defSecurityLevel " + level]
            if auth_pwd:
                lines += ["defAuthType " + str(device.get("auth_protocol", "SHA")), "defAuthPassphrase " + q(auth_pwd)]
            if auth_pwd and priv_pwd:
                lines += ["defPrivType " + str(device.get("priv_protocol", "AES")), "defPrivPassphrase " + q(priv_pwd)]
            tmpdir = tempfile.mkdtemp(dir="/dev/shm", prefix="snmpv3_")
            conf = os.path.join(tmpdir, "snmp.conf")
            fd = os.open(conf, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
            with os.fdopen(fd, "w", encoding="utf-8") as f:
                f.write("\n".join(lines) + "\n")
            env["SNMPCONFPATH"] = tmpdir + ":/etc/snmp"
            cmd = ["snmpget", "-v", "3", "-Oqv", device["ip"], device["oid"]]
        else:
            cmd = ["snmpget", "-v", ver, "-c", str(device.get("community", "public")), "-Oqv", device["ip"], device["oid"]]
        res = subprocess.run(cmd, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, timeout=5, env=env)
        if res.returncode != 0:
            return "down", None
        value = res.stdout.strip()
        if not value or value.lower().startswith(("no such object", "no such instance", "unknown object")):
            return "down", None
        return "up", value
    except Exception:
        return "down", None
    finally:
        if tmpdir:
            shutil.rmtree(tmpdir, ignore_errors=True)
def get_snmp_with_retry(device, retry_delay_sec=2):
    status, value = get_snmp_once(device)
    if status == "up":
        return status, value
    time.sleep(retry_delay_sec)
    return get_snmp_once(device)
def load_state():
    if not os.path.exists(STATE_FILE):
        return {}
    try:
        with open(STATE_FILE, "r", encoding="utf-8") as f:
            return json.load(f) or {}
    except Exception:
        return {}
def save_json_atomic(file_path, data):
    tmp = file_path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(data, f, indent=2, ensure_ascii=False)
    os.replace(tmp, file_path)
def process_device(site_name, device, dev_state):
    name = device.get("name")
    ip = device.get("ip")
    dev_type = device.get("type", "network")
    now_iso = utc_now_iso()
    now_formatted = datetime.now().strftime("%Y-%m-%d %H:%M:%S")
    snmp_value = None
    latency = None
    status, latency = ping_ip_with_retry(ip, retry_delay_sec=2)
    if dev_type == "snmp":
        snmp_status, snmp_value = get_snmp_with_retry(device, retry_delay_sec=2)
        if snmp_status != "up":
            status = "down"
    failures_count = int(dev_state.get("failures_count", 0))
    down_since = dev_state.get("down_since")
    if status == "up":
        failures_count = 0
        down_since = None
        last_status = "up"
    else:
        failures_count += 1
        if not down_since:
            down_since = now_iso
        last_status = "down"
    new_dev_state = {"failures_count": failures_count, "down_since": down_since, "last_status": last_status}
    down_duration_sec = None
    if down_since:
        try:
            t0 = datetime.fromisoformat(down_since).timestamp()
            t1 = datetime.fromisoformat(now_iso).timestamp()
            down_duration_sec = int(max(0, t1 - t0))
        except Exception:
            down_duration_sec = 0
    device_result = {"name": name, "ip": ip, "type": dev_type, "status": status, "failures_count": failures_count, "down_since": down_since, "down_duration_sec": down_duration_sec, "updated_at": now_formatted, "latency_ms": latency}
    if dev_type == "snmp":
        device_result["snmp"] = snmp_value
    else:
        device_result["latency_ms"] = latency
    return site_name, name, device_result, new_dev_state
def main():
    if not os.path.exists(INPUT_FILE):
        error_res = {"error": f"Fichier source {INPUT_FILE} introuvable."}
        print(json.dumps(error_res, ensure_ascii=False))
        return
    try:
        with open(INPUT_FILE, "r", encoding="utf-8") as f:
            sites_data = json.load(f)
    except Exception as e:
        error_res = {"error": f"Erreur lecture input JSON: {e}"}
        print(json.dumps(error_res, ensure_ascii=False))
        return
    state = load_state()
    tasks = []
    for site, devices in sites_data.items():
        for dev in devices:
            dev_name = dev.get("name")
            dev_st = state.get(dev_name, {})
            tasks.append((site, dev, dev_st))
    results_by_site = {site: [] for site in sites_data.keys()}
    new_state = {}
    with ThreadPoolExecutor(max_workers=20) as executor:
        futures = [executor.submit(process_device, site, dev, dev_st) for site, dev, dev_st in tasks]
        for f in futures:
            res = f.result()
            if res:
                site_name, dev_name, dev_res, dev_st = res
                if site_name not in results_by_site:
                    results_by_site[site_name] = []
                results_by_site[site_name].append(dev_res)
                if dev_st:
                    new_state[dev_name] = dev_st
    save_json_atomic(STATE_FILE, new_state)
    results = {"timestamp": datetime.now().strftime("%Y-%m-%d %H:%M:%S"), "sites": results_by_site}
    save_json_atomic(OUTPUT_FILE, results)
if __name__ == "__main__":
    main()
