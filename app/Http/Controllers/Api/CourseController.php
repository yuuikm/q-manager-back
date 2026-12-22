<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\CourseMaterial;
use App\Models\Test;
use App\Models\CourseCategory;
use App\Models\Certificate;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class CourseController extends Controller
{
    use \App\Http\Controllers\Concerns\ListsRecords;

    public function index(Request $request)
    {
        $admin = $this->isAdminRequest($request);
        $columns = ['id', 'title', 'slug', 'description', 'price', 'type', 'featured_image', 'schedule', 'is_published', 'is_featured',
            'views_count', 'current_students', 'completion_rate', 'created_by', 'category_id', 'created_at', 'updated_at'];

        $query = Course::query()
            ->select($columns)
            ->with([self::PUBLIC_AUTHOR, 'category:id,name,slug'])
            ->withCount([
                'materials' => fn ($q) => $q->where('is_active', true),
                'tests' => fn ($q) => $q->where('is_active', true),
                'enrollments',
            ]);

        if ($admin && $request->filled('published')) {
            $query->where('is_published', $request->boolean('published'));
        } elseif (!$admin) {
            $query->where('is_published', true);
        }

        $types = array_filter((array) $request->query('type', []));
        if ($types) {
            $query->where(function ($q) use ($types) {
                foreach ($types as $type) {
                    $q->orWhereJsonContains('type', $type);
                }
            });
        }

        $query
            ->when($request->query('category_id'), fn ($q, $id) => $q->where('category_id', $id))
            ->when($request->query('category'), fn ($q, $name) => $q->whereHas('category', fn ($c) => $c->where('name', $name)->orWhere('slug', $name)))
            ->when($request->filled('featured'), fn ($q) => $q->where('is_featured', $request->boolean('featured')))
            ->when($request->query('price') === 'free', fn ($q) => $q->where(fn ($p) => $p->whereNull('price')->orWhere('price', 0)))
            ->when($request->query('price') === 'paid', fn ($q) => $q->where('price', '>', 0))
            ->when($admin ? $request->query('author_id') : null, fn ($q, $id) => $q->where('created_by', $id))
            ->when($request->query('start_date'), fn ($q, $date) => $q->whereDate('created_at', '>=', $date))
            ->when($request->query('end_date'), fn ($q, $date) => $q->whereDate('created_at', '<=', $date))
            ->when($request->query('exclude'), fn ($q, $id) => $q->where('id', '!=', $id));

        $this->applySearch($query, $request->query('search'), ['title', 'description']);
        $this->applySort($query, $request->query('sort'), [
            'new' => ['created_at', 'desc'],
            'popular' => ['views_count', 'desc'],
            'price_asc' => ['price', 'asc'],
            'price_desc' => ['price', 'desc'],
            'title' => ['title', 'asc'],
        ], 'new');

        return response()->json($query->paginate($this->perPage($request, $admin ? 15 : 12, 50)));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'required|string',
            'content' => 'required|string',
            'price' => 'required|numeric|min:0',
            'type' => 'required|string', // Will be JSON string from frontend
            'category' => 'required|string|max:255',
            'featured_image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:10240',
            'certificate_template' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:10240',
            // removed max_students and duration_hours
            'requirements' => 'nullable|string',
            'learning_outcomes' => 'nullable|string',
            'zoom_link' => 'nullable|url',
            'schedule' => 'nullable|array',
            'is_published' => 'boolean',
            'is_featured' => 'boolean',
        ]);

        // Check if user is authenticated
        $user = $request->user();
        if (!$user) {
            return response()->json(['error' => 'User not authenticated'], 401);
        }
        $userId = $user->id;

        // Handle type - can be JSON string or array
        $typeData = $request->type;
        if (is_string($typeData)) {
            $typeData = json_decode($typeData, true);
        }
        if (!is_array($typeData)) {
            $typeData = [$typeData];
        }
        // Validate types
        $validTypes = ['online', 'self_learning', 'offline'];
        $typeData = array_filter($typeData, function($type) use ($validTypes) {
            return in_array($type, $validTypes);
        });
        if (empty($typeData)) {
            return response()->json(['error' => 'At least one valid type is required'], 422);
        }
        // Limit to 3 types
        $typeData = array_slice($typeData, 0, 3);

        $data = [
            'title' => $request->title,
            'slug' => Str::slug($request->title),
            'description' => $request->description,
            'content' => $request->input('content'),
            'price' => $request->price,
            'type' => $typeData, // Store as JSON array
            // removed max_students and duration_hours
            'requirements' => $request->requirements,
            'learning_outcomes' => $request->learning_outcomes,
            'zoom_link' => $request->zoom_link,
            'schedule' => $request->schedule,
            'is_published' => $request->is_published ?? false,
            'is_featured' => $request->is_featured ?? false,
            'created_by' => $userId,
        ];

        // Handle image uploads
        if ($request->hasFile('featured_image')) {
            $data['featured_image'] = app(\App\Services\ImageOptimizer::class)->store($request->file('featured_image'), 'courses/images');
        }

        if ($request->hasFile('certificate_template')) {
            $data['certificate_template'] = $request->file('certificate_template')->store('courses/certificates', 'public');
        }

        // Handle category - find existing or create new
        $categoryName = $request->category;
        $category = CourseCategory::where('name', $categoryName)->first();
        
        if (!$category) {
            // Create new category
            $category = CourseCategory::create([
                'name' => $categoryName,
                'slug' => Str::slug($categoryName),
            ]);
        }

        $data['category_id'] = $category->id;
        $course = Course::create($data);
        
        $course->load(['author', 'materials', 'tests', 'enrollments', 'category']);

        return response()->json($course, 201);
    }

    public function show(Request $request, string $id)
    {
        if ($this->isAdminRequest($request)) {
            $course = Course::with(['author:id,username,first_name,last_name,email', 'category', 'materials' => fn ($q) => $q->orderBy('sort_order'), 'tests'])
                ->withCount('enrollments')
                ->findOrFail($id);

            return response()->json($course);
        }

        $course = Course::with([self::PUBLIC_AUTHOR, 'category:id,name,slug'])
            ->withCount('enrollments')
            ->where('is_published', true)
            ->findOrFail($id);

        $course->increment('views_count');

        return response()->json($course->makeHidden(['zoom_link', 'certificate_template']));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $course = Course::findOrFail($id);

        $request->validate([
            'title' => ['required', 'string', 'max:255', Rule::unique('courses', 'title')->ignore($course->id)],
            'description' => 'required|string',
            'content' => 'required|string',
            'price' => 'required|numeric|min:0',
            'type' => 'required|string', // Will be JSON string from frontend
            'category' => 'required|string|max:255',
            'featured_image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:10240',
            'certificate_template' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:10240',
            // removed max_students and duration_hours
            'requirements' => 'nullable|string',
            'learning_outcomes' => 'nullable|string',
            'zoom_link' => 'nullable|url',
            'schedule' => 'nullable|array',
            'is_published' => 'boolean',
            'is_featured' => 'boolean',
        ]);

        // Handle type - can be JSON string or array
        $typeData = $request->type;
        if (is_string($typeData)) {
            $typeData = json_decode($typeData, true);
        }
        if (!is_array($typeData)) {
            $typeData = [$typeData];
        }
        // Validate types
        $validTypes = ['online', 'self_learning', 'offline'];
        $typeData = array_filter($typeData, function($type) use ($validTypes) {
            return in_array($type, $validTypes);
        });
        if (empty($typeData)) {
            return response()->json(['error' => 'At least one valid type is required'], 422);
        }
        // Limit to 3 types
        $typeData = array_slice($typeData, 0, 3);

        $data = [
            'title' => $request->title,
            'slug' => Str::slug($request->title),
            'description' => $request->description,
            'content' => $request->input('content'),
            'price' => $request->price,
            'type' => $typeData, // Store as JSON array
            // removed max_students and duration_hours
            'requirements' => $request->requirements,
            'learning_outcomes' => $request->learning_outcomes,
            'zoom_link' => $request->zoom_link,
            'schedule' => $request->schedule,
            'is_published' => $request->is_published ?? $course->is_published,
            'is_featured' => $request->is_featured ?? $course->is_featured,
        ];

        // Handle image uploads
        if ($request->hasFile('featured_image')) {
            // Delete old image
            if ($course->featured_image) {
                Storage::disk('public')->delete($course->featured_image);
            }
            $data['featured_image'] = app(\App\Services\ImageOptimizer::class)->store($request->file('featured_image'), 'courses/images');
        }

        if ($request->hasFile('certificate_template')) {
            // Delete old template
            if ($course->certificate_template) {
                Storage::disk('public')->delete($course->certificate_template);
            }
            $data['certificate_template'] = $request->file('certificate_template')->store('courses/certificates', 'public');
        }

        // Handle category - find existing or create new
        $categoryName = $request->category;
        $category = CourseCategory::where('name', $categoryName)->first();
        
        if (!$category) {
            // Create new category
            $category = CourseCategory::create([
                'name' => $categoryName,
                'slug' => Str::slug($categoryName),
            ]);
        }

        $data['category_id'] = $category->id;
        $course->update($data);
        
        $course->load(['author', 'materials', 'tests', 'enrollments', 'category']);

        return response()->json($course);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $course = Course::findOrFail($id);

        // Delete associated images
        if ($course->featured_image) {
            Storage::disk('public')->delete($course->featured_image);
        }
        if ($course->certificate_template) {
            Storage::disk('public')->delete($course->certificate_template);
        }

        // Delete the course (this will also delete pivot table entries due to cascade)
        $course->delete();

        return response()->json(['message' => 'Course deleted successfully']);
    }

    private function hasFullCourseAccess(Request $request, Course $course): bool
    {
        if ($this->isAdminRequest($request)) {
            return true;
        }

        $user = $this->optionalUser($request);
        if (!$user) {
            return false;
        }

        return $user->isAdmin() || $course->enrollments()
            ->where('user_id', $user->id)
            ->where('payment_status', 'paid')
            ->exists();
    }

    public function materials(Request $request, string $id)
    {
        $course = Course::findOrFail($id);
        $full = $this->hasFullCourseAccess($request, $course);

        if (!$course->is_published && !$this->isAdminRequest($request)) {
            return response()->json(['message' => 'Курс не найден'], 404);
        }

        $query = $course->materials()->orderBy('sort_order');
        if (!$full) {
            $query->where('is_active', true)->select('id', 'course_id', 'title', 'description', 'type', 'sort_order', 'is_required', 'is_active');
        }

        return response()->json($query->get());
    }

    public function tests(Request $request, string $id)
    {
        $course = Course::findOrFail($id);
        if (!$course->is_published && !$this->isAdminRequest($request)) {
            return response()->json(['message' => 'Курс не найден'], 404);
        }

        $tests = $course->tests()
            ->when(!$this->isAdminRequest($request), fn ($q) => $q->where('is_active', true))
            ->select('id', 'course_id', 'title', 'description', 'time_limit_minutes', 'passing_score', 'max_attempts', 'total_questions', 'is_active')
            ->get();

        return response()->json($tests);
    }

    /**
     * Get course enrollments
     */
    public function enrollments(string $id)
    {
        $course = Course::findOrFail($id);
        $enrollments = $course->enrollments()->with('user')->get();
        return response()->json($enrollments);
    }

    public function togglePublishStatus($id)
    {
        $course = Course::findOrFail($id);
        $course->update(['is_published' => !$course->is_published]);

        return response()->json([
            'message' => 'Course publish status updated successfully',
            'course' => $course->load(['author', 'category']),
        ]);
    }

    /**
     * Enroll user in course
     */
    public function enroll(Request $request, string $id)
    {
        $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'phone' => 'required|string|max:20',
            'email' => 'required|email|max:255',
            'company' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
        ]);

        $course = Course::findOrFail($id);
        
        // Check if course is published
        if (!$course->is_published) {
            return response()->json(['message' => 'Course not available for enrollment'], 404);
        }

        // Get or create user
        $user = $request->user();
        
        // If route is public, user() might be null. Try to get it from token directly.
        if (!$user && $request->bearerToken()) {
            $personalAccessToken = \App\Models\PersonalAccessToken::where('token', hash('sha256', $request->bearerToken()))->first();
            if ($personalAccessToken && (!$personalAccessToken->expires_at || !$personalAccessToken->expires_at->isPast())) {
                $user = $personalAccessToken->tokenable;
            }
        }

        if (!$user) {
            // For non-authenticated users, we'll create a record but they need to register later
            $user = null;
        }

        $existing = $course->enrollments()
            ->where('status', '!=', 'dropped')
            ->where(function ($query) use ($user, $request) {
                $query->where('email', $request->email);
                if ($user) {
                    $query->orWhere('user_id', $user->id);
                }
            })
            ->latest('enrolled_at')
            ->first();

        if ($existing) {
            return response()->json([
                'message' => $existing->payment_status === 'paid'
                    ? 'Вы уже записаны на этот курс, доступ открыт в личном кабинете.'
                    : 'Заявка на этот курс уже оформлена. Менеджер свяжется с вами для оформления договора и оплаты.',
                'payment_status' => $existing->payment_status,
            ], 409);
        }

        // Create enrollment
        $enrollmentData = [
            'course_id' => $course->id,
            'first_name' => $request->first_name,
            'last_name' => $request->last_name,
            'phone' => $request->phone,
            'email' => $request->email,
            'company' => $request->company,
            'notes' => $request->notes,
            'status' => 'created',
            'payment_status' => 'created',
            'enrolled_at' => now(),
        ];

        if ($user) {
            $enrollmentData['user_id'] = $user->id;
            
            // Update user profile with provided data safely
            try {
                $user->update([
                    'first_name' => $request->first_name,
                    'last_name' => $request->last_name,
                    'phone' => $request->phone,
                ]);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to update user profile on enrollment: ' . $e->getMessage());
            }
        }

        $enrollment = $course->enrollments()->create($enrollmentData);
        \App\Events\CourseEnrollmentSubmitted::dispatch($enrollment);

        return response()->json([
            'message' => 'Successfully enrolled in course'
        ], 201);
    }

    /**
     * Get the authenticated user's enrolled courses
     */
    public function getUserEnrolledCourses(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $enrollments = \App\Models\CourseEnrollment::with([
                'course:id,title,slug,type,price,featured_image,category_id',
                'course.category:id,name',
            ])
            ->where('user_id', $user->id)
            ->where('status', '!=', 'dropped')
            ->orderBy('enrolled_at', 'desc')
            ->get();

        return response()->json([
            'enrollments' => $enrollments,
        ]);
    }

    /**
     * Update course enrollment progress
     */
    public function updateProgress(Request $request, string $id)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $request->validate([
            'current_step_index' => 'required|integer|min:0',
            'progress_percentage' => 'nullable|integer|min:0|max:100',
        ]);

        $enrollment = \App\Models\CourseEnrollment::where('course_id', $id)
            ->where('user_id', $user->id)
            ->first();

        if (!$enrollment) {
            return response()->json(['message' => 'Not enrolled in this course'], 403);
        }

        $dataToUpdate = [
            'current_step_index' => $request->current_step_index,
        ];
        
        if ($request->has('progress_percentage')) {
            $dataToUpdate['progress_percentage'] = $request->progress_percentage;
            
            // Mark as completed if 100%
            if ($request->progress_percentage == 100 && $enrollment->status !== 'completed') {
                $dataToUpdate['status'] = 'completed';
                $dataToUpdate['completed_at'] = now();
            }
        }

        // If this is the first progress update, mark as started
        if (!$enrollment->started_at && $request->current_step_index > 0) {
            $dataToUpdate['started_at'] = now();
            if ($enrollment->status === 'enrolled') {
                $dataToUpdate['status'] = 'in_progress';
            }
        }

        $enrollment->update($dataToUpdate);

        return response()->json([
            'message' => 'Progress updated',
            'enrollment' => $enrollment
        ]);
    }

    /**
     * Get questions for a test
     */
    public function getTestQuestions(Request $request, string $id)
    {
        $test = Test::findOrFail($id);

        $allQuestions = \DB::table('test_questions')
            ->where('test_id', $id)
            ->get()
            ->map(function ($q) {
                return [
                    'id'      => $q->id,
                    'question'=> $q->question,
                    'type'    => $q->type,
                    'options' => json_decode($q->options, true),
                    'points'  => $q->points,
                ];
            })
            ->shuffle(); // randomize

        // If total_questions is set and less than all questions, take that many
        if ($test->total_questions && $test->total_questions < $allQuestions->count()) {
            $questions = $allQuestions->take($test->total_questions)->values();
        } else {
            $questions = $allQuestions->values();
        }

        return response()->json([
            'test'      => $test,
            'questions' => $questions,
        ]);
    }

    /**
     * Submit test answers and calculate score
     */
    public function submitTest(Request $request, string $id)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $test = Test::findOrFail($id);

        $request->validate([
            'answers' => 'required|array',
        ]);

        $answers = $request->answers; // ['question_id' => 'selected_answer']

        // Get questions that the user actually answered
        $questionIds = array_keys($answers);
        $questions = \DB::table('test_questions')
            ->whereIn('id', $questionIds)
            ->where('test_id', $id)
            ->get();

        // Calculate expected total points for the subset served to the student
        $poolStats = \DB::table('test_questions')
            ->where('test_id', $id)
            ->selectRaw('count(*) as count, sum(points) as total_points')
            ->first();
            
        $avgPoints = ($poolStats && $poolStats->count > 0) ? $poolStats->total_points / $poolStats->count : 5;
        $questionsToShow = $test->total_questions ?: ($poolStats ? $poolStats->count : 0);
        $totalPoints = $avgPoints * $questionsToShow;

        $earnedPoints = 0;
        $resultDetails = [];

        foreach ($questions as $q) {
            $userAnswer = $answers[$q->id] ?? null;
            $isCorrect = $userAnswer === $q->correct_answer;
            if ($isCorrect) {
                $earnedPoints += $q->points;
            }
            $resultDetails[] = [
                'question_id' => $q->id,
                'question' => $q->question,
                'user_answer' => $userAnswer,
                'correct_answer' => $q->correct_answer,
                'is_correct' => $isCorrect,
                'points' => $q->points,
                'explanation' => $q->explanation ?? null,
            ];
        }

        $scorePercentage = $totalPoints > 0 ? round(($earnedPoints / $totalPoints) * 100) : 0;
        $passed = $scorePercentage >= $test->passing_score;

        // If passed, find enrollment and issue certificate if not already given
        $certificate = null;
        if ($passed) {
            $enrollment = \App\Models\CourseEnrollment::where('course_id', $test->course_id)
                ->where('user_id', $user->id)
                ->first();

            if ($enrollment) {
                // Update enrollment status
                $enrollment->update([
                    'status' => 'completed',
                    'completed_at' => now(),
                    'final_score' => $scorePercentage,
                    'progress_percentage' => 100,
                ]);

                // Check if certificate already exists
                $existing = Certificate::where('enrollment_id', $enrollment->id)->first();
                if (!$existing) {
                    $certNumber = 'CERT-' . strtoupper(Str::random(8)) . '-' . date('Y');
                    $certificate = Certificate::create([
                        'certificate_number' => $certNumber,
                        'course_id' => $test->course_id,
                        'user_id' => $user->id,
                        'enrollment_id' => $enrollment->id,
                        'pdf_path' => '',
                        'final_score' => $scorePercentage,
                        'issued_at' => now(),
                        'is_valid' => true,
                    ]);
                } else {
                    $certificate = $existing;
                }
            }
        }

        return response()->json([
            'passed' => $passed,
            'score_percentage' => $scorePercentage,
            'earned_points' => $earnedPoints,
            'total_points' => $totalPoints,
            'passing_score' => $test->passing_score,
            'details' => $resultDetails,
            'certificate' => $certificate,
        ]);
    }

    /**
     * Get user certificates
     */
    public function getUserCertificates(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $certificates = Certificate::where('user_id', $user->id)
            ->with(['course', 'user'])
            ->orderBy('issued_at', 'desc')
            ->get();

        return response()->json(['certificates' => $certificates]);
    }

    /**
     * Public certificate verification by certificate number
     */
    public function verifyCertificate(string $number)
    {
        $certificate = Certificate::where('certificate_number', $number)
            ->with(['course', 'user'])
            ->first();

        if (!$certificate) {
            return response()->json(['message' => 'Сертификат не найден'], 404);
        }

        return response()->json([
            'certificate' => [
                'certificate_number' => $certificate->certificate_number,
                'final_score' => $certificate->final_score,
                'issued_at' => $certificate->issued_at,
                'is_valid' => $certificate->is_valid,
                'course' => [
                    'id' => $certificate->course->id,
                    'title' => $certificate->course->title,
                ],
                'user' => [
                    'first_name' => $certificate->user->first_name,
                    'last_name' => $certificate->user->last_name,
                    'username' => $certificate->user->username,
                ],
            ],
        ]);
    }
}
