FROM almalinux/9-init:latest
ARG KV=redis
RUN dnf -y -q install epel-release \
 && dnf -y -q install nginx httpd mod_ssl $KV php-cli php-pdo sqlite logrotate iproute procps-ng util-linux openssl diffutils python3 \
 && dnf clean all
