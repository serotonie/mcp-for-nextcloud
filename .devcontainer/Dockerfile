# SPDX-FileCopyrightText: 2026 MCP for Cloud contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
FROM composer:2 AS composer
FROM nextcloud:35.0.2-fpm

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer /usr/bin/composer /usr/local/bin/composer
