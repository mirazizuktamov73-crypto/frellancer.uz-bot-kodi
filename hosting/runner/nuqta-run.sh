#!/bin/sh
set -eu
export HOME=/tmp/home
mkdir -p "$HOME" /tmp/project
cp -R /input/. /tmp/project/
cd /tmp/project
case "$1" in
    web|javascript)
        if [ "$1" = web ]; then test -s index.html; fi
        if node --test > /tmp/test-results 2>&1; then
            cat /tmp/test-results
            grep -Eq '^# tests [1-9][0-9]*$' /tmp/test-results
        else
            cat /tmp/test-results
            exit 1
        fi
        ;;
    python|telegram|api|database)
        python -I /opt/nuqta/checks.py "$1"
        ;;
    android)
        export ANDROID_HOME=/opt/android
        export GRADLE_USER_HOME=/tmp/home/gradle
        export GRADLE_RO_DEP_CACHE=/opt/gradle-cache/caches
        gradle --offline --no-daemon --max-workers=1 \
          -Dorg.gradle.jvmargs="-Xmx512m -Duser.home=/tmp/home" :app:testDebugUnitTest :app:assembleDebug >&2
        grep -Eq 'tests="[1-9][0-9]*"' app/build/test-results/testDebugUnitTest/TEST-*.xml
        cat app/build/outputs/apk/debug/app-debug.apk
        ;;
    *) exit 2 ;;
esac
