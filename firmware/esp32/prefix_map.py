# Builds carry no local paths (docs/esp32-firmware.md §3): the project and PlatformIO folders are
# mapped to short names. Done here because the project path may contain spaces.
Import("env")
import os
maps = [(env.subst("$PROJECT_DIR"), "."), (os.path.expanduser("~/.platformio"), "pio")]
env.Append(CCFLAGS=["-ffile-prefix-map=%s=%s" % (src, dst) for src, dst in maps])
