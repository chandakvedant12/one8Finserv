#!/bin/bash
# Puts a build's files and test results on their own branch, so they can be fetched and looked over.
set -euo pipefail
dir=$1
branch=$2
cd "$dir"
git init -q -b "$branch"
git config user.name "github-actions[bot]"
git config user.email "41898282+github-actions[bot]@users.noreply.github.com"
git add -A
git commit -qm "Build output of ${GITHUB_SHA}"
git push -q -f "https://x-access-token:${GH_TOKEN}@github.com/${GITHUB_REPOSITORY}.git" "$branch"
