import shutil

import psutil


def metrics(path):
    disk = shutil.disk_usage(path)
    mem = psutil.virtual_memory()
    return {"cpu": psutil.cpu_percent(interval=0.1), "ram": mem.percent,
            "ram_mb": mem.total // 1024**2, "disk": round(100 * disk.used / disk.total, 1),
            "disk_free_mb": disk.free // 1024**2}
