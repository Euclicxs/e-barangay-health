<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'action' => ['sometimes', 'string', 'max:60'],
            'entity' => ['sometimes', 'string', 'max:60'],
            'role' => ['sometimes', 'in:admin,bhw,receiving'],
        ]);

        if ($validator->fails()) {
            return ApiResponse::validation($validator->errors()->messages());
        }

        $filters = $validator->validated();
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['per_page'] ?? 25);
        $query = DB::table('audit_logs as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id');

        foreach (['action' => 'a.action', 'entity' => 'a.entity_type', 'role' => 'a.actor_role'] as $filter => $column) {
            if (isset($filters[$filter]) && $filters[$filter] !== '') {
                $query->where($column, $filters[$filter]);
            }
        }

        $total = (clone $query)->count('a.id');
        $rows = $query
            ->orderByDesc('a.id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get(['a.*', 'u.username']);

        return ApiResponse::success($rows->all(), [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
        ]);
    }
}
