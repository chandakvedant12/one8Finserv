#!/bin/bash
# Builds "Curative Care.app" and a disk image, on a Mac.   build.sh <out-dir> [test]
# The app is signed "ad hoc" (no Apple developer account), so macOS asks once before opening it.
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
out=$(mkdir -p "$1" && cd "$1" && pwd)
mode=${2:-release}
work=$(mktemp -d)
app="$work/dmg/Curative Care.app"
mkdir -p "$app/Contents/MacOS" "$app/Contents/Resources" "$work/AppIcon.iconset"
flags=()
if [ "$mode" = test ]; then flags=(-D TESTING); fi
for arch in arm64 x86_64; do
  swiftc -O ${flags[@]+"${flags[@]}"} -target "$arch-apple-macos11.0" -o "$work/cc-$arch" "$here/main.swift"
done
lipo -create "$work/cc-arm64" "$work/cc-x86_64" -output "$app/Contents/MacOS/CurativeCare"
for s in 16 32 128 256 512; do
  sips -z $s $s "$here/icon-1024.png" --out "$work/AppIcon.iconset/icon_${s}x${s}.png" >/dev/null
  sips -z $((s*2)) $((s*2)) "$here/icon-1024.png" --out "$work/AppIcon.iconset/icon_${s}x${s}@2x.png" >/dev/null
done
iconutil -c icns "$work/AppIcon.iconset" -o "$app/Contents/Resources/AppIcon.icns"
cp "$here/Info.plist" "$app/Contents/Info.plist"
if [ "$mode" = test ]; then
  # the test talks to a server on the same machine
  /usr/libexec/PlistBuddy -c "Add :NSAppTransportSecurity dict" -c "Add :NSAppTransportSecurity:NSAllowsLocalNetworking bool true" "$app/Contents/Info.plist"
fi
codesign --force --deep --sign - "$app"
codesign --verify --deep --strict --verbose=2 "$app"
lipo -info "$app/Contents/MacOS/CurativeCare"
if [ "$mode" = test ]; then
  cp -R "$app" "$out/"
else
  ln -s /Applications "$work/dmg/Applications"
  hdiutil create -volname "Curative Care" -srcfolder "$work/dmg" -ov -format UDZO "$out/CurativeCare.dmg" >/dev/null
  ls -l "$out/CurativeCare.dmg"
fi
