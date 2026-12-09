#!/bin/sh
# Runs every suite against disposable engines from compose.test.yml. Fails on the first failing suite.
set -eu
php -v | head -n 1
for assertions in 1 -1; do
    echo "== zend.assertions=$assertions: unit + SQLite"
    php -d zend.assertions=$assertions vendor/bin/kaly-tests
    echo "== zend.assertions=$assertions: PostgreSQL"
    KALY_DB_TEST_DSN='pgsql:host=postgres;dbname=kaly_test' php -d zend.assertions=$assertions vendor/bin/kaly-tests
    echo "== zend.assertions=$assertions: MySQL"
    KALY_DB_TEST_DSN='mysql:host=mysql;dbname=kaly_test;charset=utf8mb4' php -d zend.assertions=$assertions vendor/bin/kaly-tests
done
echo "== typed blog example: SQLite"
php examples/typed-blog.php
