<?php

declare(strict_types=1);

namespace Raad;

use RuntimeException;

/**
 * خطأ API برمز HTTP وبيانات مرفقة — Router يعيده كـ {success:false, data, error} بالرمز المطلوب.
 * مثال: 422 من بوابة الخطر في «ضبط PHP-FPM» مع الأرقام المحسوبة لتعرضها الواجهة.
 */
class ApiException extends RuntimeException
{
    public function __construct(string $message, private readonly int $status = 422, private readonly mixed $data = null)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function data(): mixed
    {
        return $this->data;
    }
}
