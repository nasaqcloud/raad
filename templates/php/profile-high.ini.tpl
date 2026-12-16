; Raad — PHP Profile: High (Dedicated Server)
; مناسب لـ: سيرفرات مخصصة أو مواقع WooCommerce عالية الحركة
; التطبيق: apply_php_profile.sh high <version>
;
; OPcache: validate_timestamps = 1 مع revalidate_freq = 60 — كان 0 سابقاً فيُقدَّم كود قديم بعد
; التحديث التلقائي لإضافات/نواة ووردبريس حتى reload يدوي. الآن يُرى أي ملف معدَّل خلال دقيقة.
; عدد العمليات لكل موقع (max_children) لا يُضبط هنا: «تشخيص PHP ← ضبط PHP-FPM».

memory_limit = 1024M
max_execution_time = 300
max_input_time = 300
max_input_vars = 20000
upload_max_filesize = 512M
post_max_size = 544M
default_socket_timeout = 120

; OPcache — أقصى أداء
opcache.enable = 1
opcache.enable_cli = 1
opcache.memory_consumption = 512
opcache.interned_strings_buffer = 32
opcache.max_accelerated_files = 40000
opcache.validate_timestamps = 1
opcache.revalidate_freq = 60
opcache.save_comments = 1
opcache.huge_code_pages = 1

; Realpath Cache
realpath_cache_size = 16384K
realpath_cache_ttl = 3600

; APCu — local object cache
apc.enabled = 1
apc.shm_size = 128M

; Session
session.gc_maxlifetime = 7200
session.cookie_httponly = 1
; session.cookie_secure غير مُفعَّل هنا: يكسر الجلسات على المواقع العاملة بـ HTTP
; (ووردبريس/التطبيقات تضبطه تلقائياً عند HTTPS)
session.use_strict_mode = 1
; جلسات Redis لا تُضبط هنا (كلمة مرور فارغة + فشل تام إن لم يتوفر phpredis):
; configure_redis.sh يُفعّلها بملف مستقل فقط بعد التحقق من Redis وامتداد phpredis

; Error Handling (Production)
display_errors = Off
log_errors = On
; error_log غير مُحدَّد: pools PHP-FPM لكل مستخدم في EA4 لا تملك صلاحية الكتابة في
; /var/log — يبقى السلوك الافتراضي لـ cPanel (سجل خاص بكل دومين/pool)
