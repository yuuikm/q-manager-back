<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\News;
use App\Models\NewsComment;
use App\Models\NewsLike;
use App\Models\NewsCategory;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class NewsController extends Controller
{
    use \App\Http\Controllers\Concerns\ListsRecords;

    public function index(Request $request)
    {
        $admin = $this->isAdminRequest($request);
        $columns = ['id', 'title', 'slug', 'description', 'image_path', 'featured_image', 'video_link', 'is_published', 'is_featured',
            'published_at', 'views_count', 'created_by', 'category_id', 'created_at', 'updated_at'];

        $query = News::query()
            ->select($columns)
            ->with([self::PUBLIC_AUTHOR, 'category:id,name,slug'])
            ->withCount(['comments', 'likes']);

        if ($admin && $request->filled('published')) {
            $query->where('is_published', $request->boolean('published'));
        } elseif (!$admin) {
            $query->where('is_published', true);
        }

        $query
            ->when($request->filled('featured'), fn ($q) => $q->where('is_featured', $request->boolean('featured')))
            ->when($request->query('category_id'), fn ($q, $id) => $q->where('category_id', $id))
            ->when($request->query('category'), fn ($q, $name) => $q->whereHas('category', fn ($c) => $c->where('name', $name)->orWhere('slug', $name)))
            ->when($admin ? $request->query('author_id') : null, fn ($q, $id) => $q->where('created_by', $id))
            ->when($request->query('start_date'), fn ($q, $date) => $q->whereDate('created_at', '>=', $date))
            ->when($request->query('end_date'), fn ($q, $date) => $q->whereDate('created_at', '<=', $date))
            ->when($request->query('exclude'), fn ($q, $id) => $q->where('id', '!=', $id));

        $this->applySearch($query, $request->query('search'), ['title', 'description']);
        $this->applySort($query, $request->query('sort'), [
            'new' => ['created_at', 'desc'],
            'old' => ['created_at', 'asc'],
            'popular' => ['views_count', 'desc'],
        ], 'new');

        return response()->json($query->paginate($this->perPage($request, $admin ? 15 : 12, 50)));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        // Debug authentication
        Log::info('News store - Auth check:', [
            'user_id' => auth()->id(),
            'user' => auth()->user(),
            'token' => $request->bearerToken(),
        ]);

        $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'video_link' => 'nullable|url|max:500',
            'content' => 'nullable|string',
            'category' => 'nullable|string|max:255',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:10240',
            'featured_image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:10240',
            'is_published' => 'boolean',
            'is_featured' => 'boolean',
            'published_at' => 'nullable|date',
        ]);

        $user = $request->user();
        if (!$user) {
            $user = User::where('role', 'admin')->first();
            if (!$user) {
                return response()->json(['error' => 'Admin user not found'], 500);
            }
        }

        $data = [
            'title' => $request->title,
            'slug' => Str::slug($request->title),
            'description' => $request->description,
            'video_link' => $request->video_link,
            'content' => $request->input('content'),
            'is_published' => $request->is_published ?? false,
            'is_featured' => $request->is_featured ?? false,
            'published_at' => $request->published_at,
            'created_by' => $user->id,
        ];

        // Debug the data being inserted
        Log::info('News data to be inserted:', $data);

        // Handle image upload
        if ($request->hasFile('image')) {
            $data['image_path'] = app(\App\Services\ImageOptimizer::class)->store($request->file('image'), 'news/images');
        }

        if ($request->hasFile('featured_image')) {
            $data['featured_image'] = app(\App\Services\ImageOptimizer::class)->store($request->file('featured_image'), 'news/featured');
        }

        // Handle category if provided
        if ($request->has('category') && $request->category) {
            $categoryName = $request->category;
            $category = NewsCategory::where('name', $categoryName)->first();
            
            if (!$category) {
                // Create new category
                $category = NewsCategory::create([
                    'name' => $categoryName,
                    'slug' => Str::slug($categoryName),
                ]);
            }

            $data['category_id'] = $category->id;
        }

        $news = News::create($data);

        $news->load(['author', 'comments', 'likes', 'category']);

        return response()->json($news, 201);
    }

    public function show(Request $request, string $id)
    {
        $admin = $this->isAdminRequest($request);
        $news = News::with([$admin ? 'author:id,username,first_name,last_name,email' : self::PUBLIC_AUTHOR, 'category:id,name,slug'])->findOrFail($id);

        if (!$admin) {
            if (!$news->is_published) {
                return response()->json(['message' => 'Новость не найдена'], 404);
            }
            $news->increment('views_count');
        }

        return response()->json($news);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $news = News::findOrFail($id);

        $request->validate([
            'title' => ['required', 'string', 'max:255', Rule::unique('news', 'title')->ignore($news->id)],
            'description' => 'nullable|string',
            'video_link' => 'nullable|url|max:500',
            'content' => 'nullable|string',
            'category' => 'nullable|string|max:255',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:10240',
            'featured_image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:10240',
            'is_published' => 'boolean',
            'is_featured' => 'boolean',
            'published_at' => 'nullable|date',
        ]);

        $data = [
            'title' => $request->title,
            'slug' => Str::slug($request->title),
            'description' => $request->description,
            'video_link' => $request->video_link,
            'content' => $request->input('content'),
            'is_published' => $request->is_published ?? $news->is_published,
            'is_featured' => $request->is_featured ?? $news->is_featured,
            'published_at' => $request->published_at ?? $news->published_at,
        ];

        // Debug the data being updated
        Log::info('News data to be updated:', $data);

        // Handle image upload
        if ($request->hasFile('image')) {
            // Delete old image
            if ($news->image_path) {
                Storage::disk('public')->delete($news->image_path);
            }
            $data['image_path'] = app(\App\Services\ImageOptimizer::class)->store($request->file('image'), 'news/images');
        }

        if ($request->hasFile('featured_image')) {
            // Delete old featured image
            if ($news->featured_image) {
                Storage::disk('public')->delete($news->featured_image);
            }
            $data['featured_image'] = app(\App\Services\ImageOptimizer::class)->store($request->file('featured_image'), 'news/featured');
        }

        // Handle category if provided
        if ($request->has('category')) {
            if ($request->category) {
                $categoryName = $request->category;
                $category = NewsCategory::where('name', $categoryName)->first();
                
                if (!$category) {
                    // Create new category
                    $category = NewsCategory::create([
                        'name' => $categoryName,
                        'slug' => Str::slug($categoryName),
                    ]);
                }

                $data['category_id'] = $category->id;
            } else {
                // Remove category if empty
                $data['category_id'] = null;
            }
        }

        $news->update($data);

        $news->load(['author', 'comments', 'likes', 'category']);

        return response()->json($news);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $news = News::findOrFail($id);

        // Delete associated images
        if ($news->image_path) {
            Storage::disk('public')->delete($news->image_path);
        }
        if ($news->featured_image) {
            Storage::disk('public')->delete($news->featured_image);
        }

        // Delete the news (this will also delete pivot table entries due to cascade)
        $news->delete();
        return response()->json(['message' => 'News deleted successfully']);
    }

    /**
     * Toggle like for news
     */
    public function toggleLike(Request $request, string $id)
    {
        $news = News::findOrFail($id);
        $user = auth()->user();

        $like = NewsLike::where('news_id', $news->id)
                       ->where('user_id', auth()->id())
                       ->first();

        if ($like) {
            $like->delete();
            $news->decrement('likes_count');
            $liked = false;
        } else {
            NewsLike::create([
                'news_id' => $news->id,
                'user_id' => auth()->id(),
            ]);
            $news->increment('likes_count');
            $liked = true;
        }

        return response()->json([
            'liked' => $liked,
            'likes_count' => $news->fresh()->likes_count
        ]);
    }

    /**
     * Add comment to news
     */
    public function addComment(Request $request, string $id)
    {
        $request->validate([
            'content' => 'required|string|max:1000',
        ]);

        $news = News::findOrFail($id);
        $user = auth()->user();

        $comment = NewsComment::create([
            'news_id' => $news->id,
            'user_id' => auth()->id(),
            'content' => $request->input('content'),
        ]);

        $news->increment('comments_count');

        return response()->json([
            'message' => 'Comment added successfully',
            'comment' => $comment->load('user')
        ], 201);
    }

    public function togglePublishStatus($id)
    {
        $news = News::findOrFail($id);
        $news->update(['is_published' => !$news->is_published]);

        return response()->json([
            'message' => 'News publish status updated successfully',
            'news' => $news->load(['author', 'category']),
        ]);
    }
}
