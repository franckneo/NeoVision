import subprocess
OS_FAMILIES={"linux":"debian","ubuntu":"debian","debian":"debian","mint":"debian"}
def _get_debian_status(ip,user):
    ssh=["ssh","-o","StrictHostKeyChecking=accept-new","-o","ConnectTimeout=3",f"{user}@{ip}"]
    command = "if [ -f /run/reboot-required ] || [ -f /run/reboot-required.pkgs ]; then echo true; else echo false; fi"
    result=subprocess.run(ssh+[command],capture_output=True,text=True,timeout=15)
    if result.returncode!=0:
        return {"error":"ssh_failed"}
    reboot=result.stdout.strip().lower()=="true"
    result=subprocess.run(ssh+["apt list --upgradable 2>/dev/null | tail -n +2 | wc -l"],capture_output=True,text=True,timeout=30)
    if result.returncode!=0:
        return {"error":"ssh_failed"}
    try:
        updates=int(result.stdout.strip())
    except ValueError:
        return {"error":"parse_failed"}
    return {"updates_pending":updates,"reboot_required":reboot}
STATUS_CHECKS={"debian":_get_debian_status}
def get_linux_status(ip,user,server_type="linux"):
    if not isinstance(user,str) or not user.strip():
        return {"error":"missing_user"}
    family=OS_FAMILIES.get(server_type.strip().lower()) if isinstance(server_type,str) else None
    check=STATUS_CHECKS.get(family)
    if check is None:
        return {"error":"unsupported_type"}
    return check(ip,user)
