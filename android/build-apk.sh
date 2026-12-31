#!/bin/sh
# Builds the APK and copies it to dist/. Gradle caches stay outside the project folder (in ~/.cache).
set -e
cd "$(dirname "$0")"
export JAVA_HOME="${JAVA_HOME:-/opt/homebrew/opt/openjdk@17/libexec/openjdk.jdk/Contents/Home}"
export ANDROID_HOME="${ANDROID_HOME:-/opt/homebrew/share/android-commandlinetools}"
CACHE="$HOME/.cache/lmg-smsbridge"
./gradlew --project-cache-dir "$CACHE/gradle" assembleDebug "$@"
VERSION=$(sed -n 's/.*versionName = "\(.*\)"/\1/p' app/build.gradle.kts)
mkdir -p dist
cp "$CACHE/build/app/outputs/apk/debug/app-debug.apk" "dist/lmg-smsbridge-$VERSION.apk"
echo "dist/lmg-smsbridge-$VERSION.apk"
