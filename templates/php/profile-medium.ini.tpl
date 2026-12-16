; Raad — PHP Profile: Medium (VPS / Semi-Dedicated)
; مناسب لـ: سيرفرات VPS أو مواقع ووردبريس متوسطة الحجم
; التطبيق: apply_php_profile.sh medium <version>

memory_limit = 512M
max_execution_time = 120
max_input_time = 120
max_input_vars = 10000
upload_max_filesize = 128M
post_max_size = 136M
default_socket_timeout = 60

; OPcache
opcache.enable = 1
opcache.enable_cli = 0
opcache.memory_consumption = 256
opcache.interned_strings_buffer = 16
opcache.max_accelerated_files = 20000
opcache.validate_timestamps = 1
opcache.revalidate_freq = 10
opcache.save_comments = 1

; Realpath Cache
realpath_cache_size = 8192K
realpath_cache_ttl = 1200

; Session
session.gc_maxlifetime = 3600
session.cookie_httponly = 1
; session.cookie_secure غير مُفعَّل هنا: يكسر الجلسات على المواقع العاملة بـ HTTP
; (ووردبريس/التطبيقات تضبطه تلقائياً عند HTTPS)
session.use_strict_mode = 1

; Error Handling (Production)
display_errors = Off
log_errors = On
; error_log غير مُحدَّد: pools PHP-FPM لكل مستخدم في EA4 لا تملك صلاحية الكتابة في
; /var/log — يبقى السلوك الافتراضي لـ cPanel (سجل خاص بكل دومين/pool)
