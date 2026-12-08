<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AnalyticsService;
use App\Support\ApiResponse;
use App\Support\PurokAccess;
use App\Support\ReportExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class ReportsController extends Controller
{
    public function __construct(
        private readonly PurokAccess $purokAccess,
        private readonly AnalyticsService $analytics,
        private readonly ReportExportService $reports,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        return $this->respond($request, fn (array $context): array => $this->analytics->overview($context));
    }

    public function puroks(Request $request): JsonResponse
    {
        return $this->respond($request, fn (array $context): array => $this->analytics->puroks($context));
    }

    public function immunization(Request $request): JsonResponse
    {
        return $this->respond($request, fn (array $context): array => $this->analytics->immunization($context));
    }

    public function maternal(Request $request): JsonResponse
    {
        return $this->respond($request, fn (array $context): array => $this->analytics->maternal($context));
    }

    public function bloodPressure(Request $request): JsonResponse
    {
        return $this->respond($request, fn (array $context): array => $this->analytics->bloodPressure($context));
    }

    public function animalBite(Request $request): JsonResponse
    {
        return $this->respond($request, fn (array $context): array => $this->analytics->animalBite($context));
    }

    public function bhwWorkload(Request $request): JsonResponse
    {
        return $this->respond($request, fn (array $context): array => $this->analytics->bhwWorkload($context));
    }

    public function prescriptive(Request $request): JsonResponse
    {
        return $this->respond($request, fn (array $context): array => $this->analytics->prescriptive($context));
    }

    public function drilldown(Request $request): JsonResponse
    {
        $context = $this->context($request);

        if ($context instanceof JsonResponse) {
            return $context;
        }

        $validator = Validator::make($request->query(), [
            'dimension' => ['required', 'string', 'in:purok_patients,immunization_coverage,immunization_status,maternal_status,maternal_activity,bp_monthly,bp_purok,bite_monthly,referral_status,bhw_workload'],
            'key' => ['nullable', 'string', 'max:120'],
            'month' => ['nullable', 'date_format:Y-m'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $result = $this->analytics->drilldown(
            $context,
            (string) $request->query('dimension'),
            $request->query('key') !== null ? (string) $request->query('key') : null,
            $request->query('month') !== null ? (string) $request->query('month') : null,
        );

        if ($result === null) {
            return ApiResponse::validation(['dimension' => 'Unsupported drill-down dimension.']);
        }

        return ApiResponse::success($result);
    }

    public function report(Request $request, string $type): JsonResponse
    {
        $context = $this->context($request);

        if ($context instanceof JsonResponse) {
            return $context;
        }

        if (! $this->reports->supports($type)) {
            return ApiResponse::error('NOT_FOUND', 'Unknown report type.', 404);
        }

        return ApiResponse::success($this->reports->generate($type, $context));
    }

    /**
     * @param  callable(array<string, mixed>): array  $resolver
     */
    private function respond(Request $request, callable $resolver): JsonResponse
    {
        $context = $this->context($request);

        if ($context instanceof JsonResponse) {
            return $context;
        }

        return ApiResponse::success($resolver($context));
    }

    /**
     * @return array<string, mixed>|JsonResponse
     */
    private function context(Request $request): array|JsonResponse
    {
        /** @var User|null $user */
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || ! in_array($user->role, ['admin', 'bhw'], true)) {
            return ApiResponse::error('FORBIDDEN', 'Reports are available to administrators and BHWs only.', 403);
        }

        $validator = Validator::make($request->query(), [
            'period' => ['sometimes', 'string', 'in:all,current_month,previous_month,current_quarter,current_year,custom'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
            'purok_id' => ['nullable', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $period = (string) $request->query('period', 'all');

        if (! in_array($period, ['all', 'current_month', 'previous_month', 'current_quarter', 'current_year', 'custom'], true)) {
            $period = 'all';
        }

        [$start, $end] = $this->dateRange($period, $request);

        if ($period === 'custom' && ($start === null || $end === null)) {
            return ApiResponse::validation(['date_range' => 'Both start and end dates must be valid dates for a custom range.']);
        }

        if ($start !== null && $end !== null && $start > $end) {
            return ApiResponse::validation(['date_range' => 'Start date must not be after end date.']);
        }

        $ids = $this->purokAccess->idsFor($user);
        $purokId = null;

        if ($request->filled('purok_id')) {
            $purokId = (int) $request->query('purok_id');

            if (! $this->purokAccess->contains($user, $purokId)) {
                return ApiResponse::error('FORBIDDEN', 'You do not have access to this Purok.', 403);
            }

            $ids = [$purokId];
        }

        return [
            'ids' => array_map('intval', $ids),
            'period' => $period,
            'purok_id' => $purokId,
            'start' => $start,
            'end' => $end,
        ];
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function dateRange(string $period, Request $request): array
    {
        $now = Carbon::now();

        return match ($period) {
            'current_month' => [$now->copy()->startOfMonth()->toDateString(), $now->copy()->endOfMonth()->toDateString()],
            'previous_month' => [$now->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(), $now->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()],
            'current_quarter' => [$now->copy()->firstOfQuarter()->toDateString(), $now->copy()->lastOfQuarter()->toDateString()],
            'current_year' => [$now->copy()->startOfYear()->toDateString(), $now->copy()->endOfYear()->toDateString()],
            'custom' => [
                $request->query('start_date') !== null ? (string) $request->query('start_date') : null,
                $request->query('end_date') !== null ? (string) $request->query('end_date') : null,
            ],
            default => [null, null],
        };
    }
}
