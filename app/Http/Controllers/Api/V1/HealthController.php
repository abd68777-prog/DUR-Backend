<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use OpenApi\Attributes as OA;
use Throwable;

/**
 * للداشبورد تبع المراقبة، كل دقيقة: قاعدة البيانات والكاش شغّالين، ومعهم
 * استهلاك القرص. لكل خدمة بس ok أو fail، والسبب بينكتب باللوغ.
 *
 * ما في فحص queue: التطبيق ما بيبعت ولا job، فما في worker ينفحص.
 */
#[OA\Schema(
    schema: 'HealthResponse',
    properties: [
        new OA\Property(property: 'status', type: 'string', enum: ['ok', 'fail'], example: 'ok'),
        new OA\Property(
            property: 'checks',
            type: 'object',
            properties: [
                new OA\Property(property: 'database', type: 'string', enum: ['ok', 'fail'], example: 'ok'),
                new OA\Property(property: 'cache', type: 'string', enum: ['ok', 'fail'], example: 'ok'),
                new OA\Property(
                    property: 'disk',
                    description: 'Numbers only; never affects status. Left out when the disk cannot be read.',
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'used_percent', type: 'number', format: 'float', example: 72.4),
                        new OA\Property(property: 'free_gb', type: 'number', format: 'float', description: 'GiB', example: 27.6),
                        new OA\Property(property: 'total_gb', type: 'number', format: 'float', description: 'GiB', example: 100),
                    ]
                ),
            ]
        ),
    ]
)]
class HealthController extends Controller
{
    #[OA\Get(
        path: '/v1/health',
        summary: 'Health check',
        description: 'For the monitoring dashboard, polled every minute. No auth, no rate limit, Cache-Control: no-store. Returns 503 when the database or cache is down. Disk usage is reported as numbers and never changes the status code.',
        tags: ['Health'],
        responses: [
            new OA\Response(response: 200, description: 'The app can serve requests', content: new OA\JsonContent(ref: '#/components/schemas/HealthResponse')),
            new OA\Response(response: 503, description: 'The database or cache is down (status: fail)', content: new OA\JsonContent(ref: '#/components/schemas/HealthResponse')),
        ]
    )]
    public function __invoke(): JsonResponse
    {
        $checks = [
            'database' => $this->check('database', fn () => DB::connection()->select('select 1')),
            'cache' => $this->check('cache', fn () => Cache::get('health:probe')),
        ];

        $healthy = ! in_array('fail', $checks, true);

        $disk = $this->disk();
        if ($disk !== null) {
            $checks['disk'] = $disk;
        }

        return response()
            ->json(['status' => $healthy ? 'ok' : 'fail', 'checks' => $checks], $healthy ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }

    /**
     * @param  callable(): mixed  $probe
     * @return 'ok'|'fail'
     */
    private function check(string $part, callable $probe): string
    {
        try {
            $probe();

            return 'ok';
        } catch (Throwable $e) {
            // error مش warning: LOG_LEVEL بالإنتاج هو error.
            Log::error("Health check: the {$part} is down.", ['exception' => $e::class, 'message' => $e->getMessage()]);

            return 'fail';
        }
    }

    /**
     * استهلاك القسم اللي عليه المشروع. null إذا ما انقرأ، فالحقل بينشال
     * بدل ما نبعت أصفار.
     *
     * @return array{used_percent: float, free_gb: float, total_gb: float}|null
     */
    private function disk(): ?array
    {
        $total = @disk_total_space(base_path());
        $free = @disk_free_space(base_path());

        if (! $total || $free === false) {
            return null;
        }

        return [
            'used_percent' => round(($total - $free) / $total * 100, 1),
            'free_gb' => round($free / 1024 ** 3, 1),
            'total_gb' => round($total / 1024 ** 3, 1),
        ];
    }
}
