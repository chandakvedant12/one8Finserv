#!/bin/bash
# Installs the app on an Android emulator and uses it.   test.sh <results-dir> <app.apk> <test.apk>
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
out=$(cd "$1" && pwd)
apk=$2
testapk=$3
sdk=${ANDROID_HOME:-$ANDROID_SDK_ROOT}
export PATH="$sdk/platform-tools:$PATH"
image="system-images;android-34;google_apis;x86_64"
{ yes || true; } | "$sdk"/cmdline-tools/latest/bin/sdkmanager "$image" emulator platform-tools > /dev/null
echo no | "$sdk"/cmdline-tools/latest/bin/avdmanager create avd -n cc -k "$image" --device pixel_5 --force > /dev/null
export ANDROID_AVD_HOME=${ANDROID_AVD_HOME:-$HOME/.android/avd}
[ -d "$ANDROID_AVD_HOME/cc.avd" ] || export ANDROID_AVD_HOME=${XDG_CONFIG_HOME:-$HOME/.config}/.android/avd
nohup "$sdk"/emulator/emulator -avd cc -no-window -no-audio -no-boot-anim -gpu swiftshader_indirect -no-snapshot > "$out/emulator.log" 2>&1 &
timeout 120 adb wait-for-device
for i in $(seq 1 200); do
  [ "$(adb shell getprop sys.boot_completed 2>/dev/null | tr -d '\r')" = 1 ] && break
  sleep 3
done
sleep 10
adb shell input keyevent 82 || true
for s in window_animation_scale transition_animation_scale animator_duration_scale; do adb shell settings put global $s 0; done

site=$(mktemp -d)
"$here/../testserver.sh" "$site"

# 1. the real app, as it will be downloaded: it must open the live sign-in screen
adb install -r "$apk"
adb shell am start -W -n com.one8finserv.curativecare/.MainActivity
sleep 30
adb exec-out screencap -p > "$out/1-live.png"
adb shell uiautomator dump /sdcard/ui.xml > /dev/null
adb shell cat /sdcard/ui.xml > "$out/1-live.xml"
adb uninstall com.one8finserv.curativecare > /dev/null

# 2. the test build against the server on this machine
adb reverse tcp:8123 tcp:8123
adb install -r "$testapk"
CC_PASS=$(cat "$site/pass") CC_DATA="$site/curativecare-data" node "$here/e2e.mjs" "$out"
