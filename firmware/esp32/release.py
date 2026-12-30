# After each build: one file with everything a new board needs (bootloader, partition table, boot
# selector, firmware), to flash at address 0 with esptool or from the browser flasher (flasher/), in
# firmware/esp32/dist/ (not in git). Also writes the browser flasher's manifest.json.
import json
import os
import shutil
import subprocess

Import("env")  # noqa: F821 (PlatformIO)


def merge(source, target, env):
    build = env.subst("$BUILD_DIR")
    version = env.GetProjectConfig().get("common", "fw_version")
    name = "lmg-smsbridge-esp32-%s-%s.bin" % (env.subst("$PIOENV"), version)
    dist = os.path.join(env.subst("$PROJECT_DIR"), "dist")
    os.makedirs(dist, exist_ok=True)
    board = env.BoardConfig()
    esptool = os.path.join(env.PioPlatform().get_package_dir("tool-esptool"), "esptool")
    boot_app0 = os.path.join(env.PioPlatform().get_package_dir("framework-arduinoespressif32"),
                             "tools", "partitions", "boot_app0.bin")
    out = os.path.join(dist, name)
    subprocess.check_call([
        esptool, "--chip", "esp32", "merge-bin", "-o", out,
        "--flash-mode", board.get("build.flash_mode", "dio"),
        "--flash-freq", board.get("build.f_flash", "40000000L").replace("000000L", "m"),
        "--flash-size", board.get("upload.flash_size", "4MB"),
        "0x1000", os.path.join(build, "bootloader.bin"),
        "0x8000", os.path.join(build, "partitions.bin"),
        "0xe000", boot_app0,
        "0x10000", os.path.join(build, "firmware.bin"),
    ], stdout=subprocess.DEVNULL)
    manifest = {
        "name": "LMG-smsBridge ESP32 (%s)" % env.subst("$PIOENV"),
        "version": version,
        "new_install_prompt_erase": True,
        "builds": [{"chipFamily": "ESP32", "parts": [{"path": name, "offset": 0}]}],
    }
    with open(os.path.join(dist, "manifest-%s.json" % env.subst("$PIOENV")), "w") as f:
        json.dump(manifest, f, indent=2)
    print("Single image: dist/%s (%d KB)" % (name, os.path.getsize(out) // 1024))


def copy_flasher():
    # On every run, so a change to the page alone reaches dist/ too.
    dist = os.path.join(env.subst("$PROJECT_DIR"), "dist")  # noqa: F821
    os.makedirs(dist, exist_ok=True)
    shutil.copy(os.path.join(env.subst("$PROJECT_DIR"), "flasher", "index.html"), os.path.join(dist, "index.html"))  # noqa: F821


copy_flasher()
env.AddPostAction("$BUILD_DIR/${PROGNAME}.bin", merge)  # noqa: F821
