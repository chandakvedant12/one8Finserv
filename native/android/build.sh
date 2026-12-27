#!/bin/bash
# Builds the Android app without Gradle. Meant for a throwaway build machine.
#   build.sh <out-dir> [start-url] [test]
# Each build is signed with a new key that is discarded with the build machine: no signing key is kept anywhere.
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
out=$(mkdir -p "$1" && cd "$1" && pwd)
url=${2:-https://one8finserv.com/curativecare/}
mode=${3:-release}
sdk=${ANDROID_HOME:-$ANDROID_SDK_ROOT}
bt=$(ls -d "$sdk"/build-tools/* | sort -V | tail -1)
[ -f "$sdk/platforms/android-34/android.jar" ] || { yes || true; } | "$sdk"/cmdline-tools/latest/bin/sdkmanager "platforms;android-34" >/dev/null
jar="$sdk/platforms/android-34/android.jar"
work=$(mktemp -d)
cp -r "$here/res" "$work/res"
printf '<?xml version="1.0" encoding="utf-8"?>\n<resources><string name="start_url" translatable="false">%s</string></resources>\n' "$url" > "$work/res/values/strings.xml"
cp "$here/AndroidManifest.xml" "$work/AndroidManifest.xml"
name=CurativeCare.apk
if [ "$mode" = test ]; then
  # only for the automated test against a local server; never published
  sed -i 's/android:usesCleartextTraffic="false"/android:usesCleartextTraffic="true" android:debuggable="true"/' "$work/AndroidManifest.xml"
  name=CurativeCare-test.apk
fi
"$bt"/aapt2 compile --dir "$work/res" -o "$work/res.zip"
"$bt"/aapt2 link -o "$work/base.apk" -I "$jar" --manifest "$work/AndroidManifest.xml" --java "$work/gen" \
  --min-sdk-version 24 --target-sdk-version 34 --version-code 1 --version-name 1.0 "$work/res.zip"
mkdir -p "$work/classes" "$work/dex"
javac -nowarn -source 8 -target 8 -bootclasspath "$jar" -classpath "$jar" -d "$work/classes" \
  $(find "$work/gen" "$here/java" -name '*.java')
"$bt"/d8 --release --lib "$jar" --min-api 24 --output "$work/dex" $(find "$work/classes" -name '*.class')
cp "$work/base.apk" "$work/unaligned.apk"
(cd "$work/dex" && zip -q "$work/unaligned.apk" classes.dex)
"$bt"/zipalign -f 4 "$work/unaligned.apk" "$work/aligned.apk"
pass=$(openssl rand -hex 24)
keytool -genkeypair -keystore "$work/key.p12" -storetype PKCS12 -storepass "$pass" -keypass "$pass" -alias cc \
  -keyalg RSA -keysize 2048 -validity 10000 -dname "CN=Curative Care, O=Curative Care Physiotherapy, C=IN" >/dev/null 2>&1
"$bt"/apksigner sign --v4-signing-enabled false --ks "$work/key.p12" --ks-pass "pass:$pass" --out "$out/$name" "$work/aligned.apk"
"$bt"/apksigner verify --verbose "$out/$name"
"$bt"/aapt2 dump badging "$out/$name" | head -8
ls -l "$out/$name"
