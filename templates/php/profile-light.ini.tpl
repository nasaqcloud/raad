; Raad — PHP Profile: Light (Shared Hosting)
; مناسب لـ: سيرفرات الاستضافة المشتركة أو المواقع الصغيرة
; التطبيق: apply_php_profile.sh light <version>

memory_limit = 256M
max_execution_time = 60
max_input_time = 60
max_input_vars = 5000
upload_max_filesize = 64M
post_max_size = 68M
default_socket_timeout = 30

; OPcache
opcache.enable = 1
opcache.enable_cli = 0
opcache.memory_consumption = 128
opcache.interned_strings_buffer = 8
opcache.max_accelerated_files = 10000
opcache.validate_timestamps = 1
opcache.revalidate_freq = 2
opcache.save_comments = 1

; Realpath Cache
realpath_cache_size = 4096K
realpath_cache_ttl = 600

; Session
session.gc_maxlifetime = 1440
session.cookie_httponly = 1
; session.cookie_secure غير مُفعَّل هنا: يكسر الجلسات على المواقع العاملة بـ HTTP
; (ووردبريس/التطبيقات تضبطه تلقائياً عند HTTPS)
session.use_strict_mode = 1

; Error Handling (Production)
display_errors = Off
log_errors = On
; error_log غير مُحدَّد: pools PHP-FPM لكل مستخدم في EA4 لا تملك صلاحية الكتابة في
; /var/log — يبقى السلوك الافتراضي لـ cPanel (سجل خاص بكل دومين/pool)
