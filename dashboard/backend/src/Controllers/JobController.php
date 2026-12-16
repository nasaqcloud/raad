<?php

declare(strict_types=1);

namespace Raad\Controllers;

use Raad\Services\JobRunner;

/**
 * JobController — نقاط نهاية متابعة المهام الخلفية الطويلة وبث سجلاتها مباشرة للواجهة.
 */
class JobController
{
    private JobRunner $jobs;

    /**
     * @param JobRunner|null $jobs محرّك المهام (اختياري للحقن في الاختبارات)
     */
    public function __construct(?JobRunner $jobs = null)
    {
        $this->jobs = $jobs ?? new JobRunner();
    }

    /**
     * GET /api/jobs — سرد أحدث المهام (بما فيها الجارية حاليًا).
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function index(array $request): array
    {
        $limit = isset($request['limit']) && is_numeric($request['limit'])
            ? (int) $request['limit']
            : 10;

        return ['jobs' => $this->jobs->listRecent($limit)];
    }

    /**
     * GET /api/jobs/{id}?offset=0 — قراءة حالة المهمة والجزء الجديد من المخرجات.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function show(array $request): array
    {
        $id     = (string) ($request['id'] ?? '');
        $offset = isset($request['offset']) && is_numeric($request['offset'])
            ? (int) $request['offset']
            : 0;

        return $this->jobs->getStatus($id, $offset);
    }
}
