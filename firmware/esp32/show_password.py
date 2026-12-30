# After "pio run -t upload": restarts the board, reads its first lines on the serial port and shows the
# set-up Wi-Fi name and factory password, to write on a label for the board (docs/esp32-firmware.md §5).
import time

Import("env")  # noqa: F821 (PlatformIO)


def show_password(source, target, env):
    import serial  # PlatformIO's own Python has pyserial

    port = env.subst("$UPLOAD_PORT")
    if not port:
        return
    print("\nReading the board's start (up to 40 s)…")
    found = {}
    try:
        with serial.Serial(port, 115200, timeout=0.2) as s:
            s.dtr = False
            s.rts = True  # reset into the new firmware
            time.sleep(0.1)
            s.rts = False
            buf, end = b"", time.time() + 40
            while time.time() < end and "pass" not in found:
                buf += s.read(256)
                for line in buf.decode("utf-8", "replace").splitlines():
                    if line.startswith("device key:"):
                        found["key"] = line.split(":", 1)[1].strip()
                    if line.startswith("configuration Wi-Fi:"):
                        rest = line.split(":", 1)[1]
                        if "password:" in rest:
                            found["ssid"] = rest.split("password:")[0].strip()
                            found["pass"] = rest.split("password:")[1].strip()
    except Exception as e:  # the port may be busy (a monitor open): flashing still worked
        print("Could not read the board: %s" % e)
        return
    if "pass" not in found:
        print("The board did not print its password; open the serial monitor and press its reset button.")
        return
    bar = "=" * 60
    print("\n%s\n  LMG-smsBridge board ready — write this on its label:\n" % bar)
    print("  Set-up Wi-Fi : %s" % found["ssid"])
    print("  Password     : %s" % found["pass"])
    if "key" in found:
        print("  Device key   : %s" % found["key"])
    print("\n  It stays the same after a factory reset (BOOT 15 s).\n%s\n" % bar)


env.AddPostAction("upload", show_password)  # noqa: F821
