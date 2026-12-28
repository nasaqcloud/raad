# AlmaLinux 9 مع مستودع EasyApache 4 الرسمي من cPanel، بلا cPanel نفسه.
# كل المصادر https: بعض مزوّدي الإنترنت يحوّلون http إلى صفحاتهم.
FROM almalinux/9-init
RUN cd /etc/yum.repos.d && sed -i 's/^mirrorlist=/#&/; s|^# *baseurl=.*almalinux.org/almalinux|baseurl=https://repo.almalinux.org/almalinux|' almalinux*.repo \
 && sed -i '/^\[crb\]/,/^\[/s/enabled=0/enabled=1/' almalinux-crb.repo \
 && printf '[epel]\nname=epel\nbaseurl=https://dl.fedoraproject.org/pub/epel/9/Everything/x86_64/\ngpgcheck=1\ngpgkey=https://dl.fedoraproject.org/pub/epel/RPM-GPG-KEY-EPEL-9\nenabled=1\n' > epel.repo \
 && printf '[EA4]\nname=EA4\nbaseurl=https://httpupdate.cpanel.net/cpanelsync/repos/CentOS/9/EA4/\ngpgcheck=1\ngpgkey=https://securedownloads.cpanel.net/cPanelPublicPkgKey.asc\nenabled=1\n' > EA4.repo
# cPanel يحمل PHP 8.1 أو أحدث، والافتراضي في AlmaLinux 9 هو 8.0
RUN dnf -y -q module enable php:8.3 && dnf -y -q install rpm-build perl-interpreter php-cli php-pdo php-process cronie sqlite procps-ng openssl
# حزمة تقدّم ما تطلبه حزم ea-* من cPanel نفسه، بلا أي وظيفة
RUN mkdir -p /tmp/s && cd /tmp/s && printf '%s\n' 'Name: cpanel-stub' 'Version: 1' 'Release: 1' 'Summary: stub' 'License: MIT' 'BuildArch: noarch' 'AutoReqProv: no' \
    'Provides: cpanel-perl' '%description' 'stub' '%install' 'mkdir -p %{buildroot}/usr/local/cpanel/3rdparty/bin' 'ln -s /usr/bin/perl %{buildroot}/usr/local/cpanel/3rdparty/bin/perl' \
    '%files' '/usr/local/cpanel/3rdparty/bin/perl' > s.spec && rpmbuild --quiet -bb --define '_topdir /tmp/s' s.spec && rpm -i noarch/*.rpm RPMS/noarch/*.rpm 2>/dev/null || rpm -i /tmp/s/RPMS/noarch/*.rpm
# PHP الخاص بـ cPanel في مكانه: ea-php-cli يملك /usr/bin/php ويتعارض مع php-cli
RUN cp /usr/bin/php /usr/local/cpanel/3rdparty/bin/php && rpm -e --nodeps php-cli
RUN dnf -y -q --setopt=install_weak_deps=0 install ea-apache24 ea-apache24-mod_mpm_prefork ea-apache24-mod_cgi ea-apache24-mod_ssl \
    ea-php83 ea-php83-php-common ea-php83-php-cli ea-php83-php-mbstring ea-php83-php-mysqlnd ea-php84 ea-php84-php-common ea-php84-php-cli ea-php84-php-mysqlnd
SHELL ["/bin/bash", "-c"]
# حزم الاختبار في الكاش مسبقًا: التشغيل سريع ولا يفشل بانقطاع التنزيل
RUN echo keepcache=1 >> /etc/dnf/dnf.conf && for i in 1 2 3 4 5 6; do dnf -y -q install --downloadonly --setopt=retries=20 \
      ea-apache24-mod_{headers,expires,deflate,proxy,proxy_http,proxy_fcgi,remoteip} ea-php85 ea-php85-php-{cli,common,mysqlnd} \
      ea-php8{3,4,5}-php-{fpm,opcache,pdo,gd,exif,fileinfo,intl,mbstring,xml,curl,zip,iconv,bcmath,soap,sodium,posix,sockets,calendar} \
      ea-php83-php-{memcached,imap} && exit 0; sleep 2; done; exit 1
