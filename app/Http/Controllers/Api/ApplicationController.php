<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DocumentPurchase;
use App\Models\CourseEnrollment;
use App\Models\Lead;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ApplicationController extends Controller
{
    use \App\Http\Controllers\Concerns\ListsRecords;

    public function index(Request $request)
    {
        $type = $request->query('type');
        $status = $request->query('payment_status');
        $search = trim((string) $request->query('search'));

        $like = function ($query, array $columns) use ($search) {
            if ($search === '') {
                return $query;
            }
            return $query->where(function ($q) use ($columns, $search) {
                foreach ($columns as $column) {
                    $q->orWhere($column, 'like', "%{$search}%");
                }
            });
        };

        $documents = DB::table('document_purchases as p')
            ->leftJoin('documents as d', 'd.id', '=', 'p.document_id')
            ->selectRaw("p.id, 'document' as type, p.document_id as item_id, COALESCE(d.title, 'Удалённый документ') as item_title,
                p.first_name, p.last_name, p.phone, p.email, p.company, p.notes, p.price_paid as price,
                COALESCE(p.payment_status, 'created') as payment_status, p.user_id, p.created_at")
            ->when($status, fn ($q) => $q->where('p.payment_status', $status));
        $like($documents, ['p.first_name', 'p.last_name', 'p.email', 'p.phone', 'd.title']);

        $courses = DB::table('course_enrollments as e')
            ->leftJoin('courses as c', 'c.id', '=', 'e.course_id')
            ->selectRaw("e.id, 'course' as type, e.course_id as item_id, COALESCE(c.title, 'Удалённый курс') as item_title,
                e.first_name, e.last_name, e.phone, e.email, e.company, e.notes, COALESCE(c.price, 0) as price,
                COALESCE(e.payment_status, 'created') as payment_status, e.user_id, e.created_at")
            ->when($status, fn ($q) => $q->where('e.payment_status', $status));
        $like($courses, ['e.first_name', 'e.last_name', 'e.email', 'e.phone', 'c.title']);

        $parts = collect(['document' => $documents, 'course' => $courses])
            ->when($type, fn ($all) => $all->only([$type]))
            ->values();

        if ($parts->isEmpty()) {
            return response()->json(['data' => [], 'current_page' => 1, 'last_page' => 1, 'per_page' => $this->perPage($request, 20), 'total' => 0]);
        }

        $union = $parts->shift();
        foreach ($parts as $part) {
            $union->unionAll($part);
        }

        $applications = DB::query()
            ->fromSub($union, 'applications')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request, 20));

        $users = \App\Models\User::whereIn('id', collect($applications->items())->pluck('user_id')->filter()->unique())
            ->get(['id', 'username', 'email'])
            ->keyBy('id');

        $applications->getCollection()->transform(function ($row) use ($users) {
            $row->user = $row->user_id && isset($users[$row->user_id]) ? $users[$row->user_id] : null;
            unset($row->user_id);
            return $row;
        });

        $counts = [
            'document' => DocumentPurchase::selectRaw("COALESCE(payment_status, 'created') as status, COUNT(*) as total")->groupByRaw("COALESCE(payment_status, 'created')")->pluck('total', 'status'),
            'course' => CourseEnrollment::selectRaw("COALESCE(payment_status, 'created') as status, COUNT(*) as total")->groupByRaw("COALESCE(payment_status, 'created')")->pluck('total', 'status'),
        ];

        return response()->json(array_merge($applications->toArray(), ['counts' => $counts]));
    }

    /**
     * Update application payment status
     */
    public function updateStatus(Request $request, string $type, int $id)
    {
        if ($type === 'lead') {
            $lead = Lead::findOrFail($id);
            $newStatus = $request->payment_status ?? $request->status ?? 'contacted';
            $lead->update(['status' => $newStatus]);

            return response()->json([
                'message' => 'Статус лида обновлён',
                'application' => $lead,
            ]);
        }

        $request->validate([
            'payment_status' => 'required|in:created,contract,paid',
        ]);

        $newStatus = $request->payment_status;

        if ($type === 'document') {
            $purchase = DocumentPurchase::findOrFail($id);
            $purchase->update(['payment_status' => $newStatus]);

            // If paid, also mark status as completed for backward compatibility
            if ($newStatus === 'paid') {
                $purchase->update([
                    'status' => 'completed',
                    'purchased_at' => $purchase->purchased_at ?? now(),
                ]);
            }

            return response()->json([
                'message' => 'Статус заявки обновлён',
                'application' => $purchase,
            ]);
        }

        if ($type === 'course') {
            $enrollment = CourseEnrollment::findOrFail($id);
            $enrollment->update(['payment_status' => $newStatus]);

            // If paid, mark enrollment as ready for course access
            if ($newStatus === 'paid' && $enrollment->status === 'created') {
                $enrollment->update(['status' => 'enrolled']);
            }

            return response()->json([
                'message' => 'Статус заявки обновлён',
                'application' => $enrollment,
            ]);
        }

        return response()->json(['message' => 'Неверный тип заявки'], 400);
    }

    /**
     * Get current user's applications (for frontend profile page)
     */
    public function userApplications(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $applications = [];

        // Document purchases
        $purchases = DocumentPurchase::with(['document.category'])
            ->where('user_id', $user->id)
            ->orderBy('created_at', 'desc')
            ->get();

        foreach ($purchases as $purchase) {
            $applications[] = [
                'id' => $purchase->id,
                'type' => 'document',
                'item_title' => $purchase->document ? $purchase->document->title : 'Удалённый документ',
                'item_id' => $purchase->document_id,
                'price' => $purchase->price_paid,
                'payment_status' => $purchase->payment_status ?? 'created',
                'status' => $purchase->status,
                'created_at' => $purchase->created_at,
                'document' => $purchase->document,
            ];
        }

        // Course enrollments
        $enrollments = CourseEnrollment::with(['course.category', 'course.author'])
            ->where('user_id', $user->id)
            ->orderBy('created_at', 'desc')
            ->get();

        foreach ($enrollments as $enrollment) {
            $applications[] = [
                'id' => $enrollment->id,
                'type' => 'course',
                'item_title' => $enrollment->course ? $enrollment->course->title : 'Удалённый курс',
                'item_id' => $enrollment->course_id,
                'price' => $enrollment->course ? $enrollment->course->price : 0,
                'payment_status' => $enrollment->payment_status ?? 'created',
                'status' => $enrollment->status,
                'created_at' => $enrollment->created_at,
                'course' => $enrollment->course,
                'enrollment_status' => $enrollment->status,
                'progress_percentage' => $enrollment->progress_percentage,
            ];
        }

        // Sort by created_at desc
        usort($applications, function ($a, $b) {
            return strtotime($b['created_at']) - strtotime($a['created_at']);
        });

        return response()->json([
            'applications' => $applications,
        ]);
    }
}
