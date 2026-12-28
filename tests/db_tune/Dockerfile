# صورة خادم رسمية + PHP وlogrotate (لاختبار الإعداد الأول وتدوير السجل) — يبنيها run.sh
ARG BASE
FROM ${BASE}
USER root
RUN if command -v apt-get >/dev/null; then \
        apt-get update -qq && apt-get install -y -qq --no-install-recommends php-cli php-sqlite3 logrotate; \
    else microdnf module enable -y php:8.2 && microdnf install -y php-cli php-pdo logrotate; fi >/tmp/pkg.log 2>&1 || { tail -5 /tmp/pkg.log; exit 1; }
