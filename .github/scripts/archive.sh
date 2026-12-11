#!/usr/bin/env bash
# Packs the release archive from a checkout whose frontend is already built.
#
#   bash archive.sh                # panel.tar.gz，不含 vendor
#   bash archive.sh --with-vendor  # panel-full.tar.gz，含 vendor，供国内直接部署
set -euo pipefail

rm -rf node_modules tests CONTRIBUTING.md flake.lock flake.nix phpunit.xml shell.nix

# 打包前先清掉构建留下的运行时文件：release 作业的 composer install 会触发
# package:discover，在 storage/logs 写日志、在 bootstrap/cache 写发现缓存。
# 它们会随压缩包上线并被当成线上日志继续写，过期的发现缓存也可能让新安装读到旧配置。
# 目录本身保留（里面有 .gitignore），只清内容。
rm -rf storage/logs/*.log \
    storage/framework/cache/data/* \
    storage/framework/sessions/* \
    storage/framework/views/* \
    storage/framework/testing/* \
    storage/clockwork/* \
    bootstrap/cache/*.php

if [[ "${1:-}" == "--with-vendor" ]]; then
    tar -czf panel-full.tar.gz --exclude=panel.tar.gz * .editorconfig .env.example .gitignore .oxfmtrc.json
    exit 0
fi

tar -czf panel.tar.gz * .editorconfig .env.example .gitignore .oxfmtrc.json
