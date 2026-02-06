<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use NLD\PersistRelationships\PersistWithRelationships;

// --- Test Models ---

class Post extends Model
{
    protected $guarded = [];

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    public function notes(): MorphMany
    {
        return $this->morphMany(Note::class, 'notable');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->withPivot('sort_order');
    }
}

class Comment extends Model
{
    protected $guarded = [];
}

class NoTimestampComment extends Model
{
    protected $table = 'no_ts_comments';

    public $timestamps = false;

    protected $guarded = [];
}

class PostWithNoTsComments extends Model
{
    protected $table = 'posts';

    protected $guarded = [];

    public function comments(): HasMany
    {
        return $this->hasMany(NoTimestampComment::class, 'post_id');
    }
}

class Note extends Model
{
    protected $guarded = [];

    public function notable()
    {
        return $this->morphTo();
    }
}

class Tag extends Model
{
    protected $guarded = [];

    public $timestamps = false;
}

// --- Setup ---

beforeEach(function () {
    Schema::create('posts', function (Blueprint $table) {
        $table->id();
        $table->string('title')->nullable();
        $table->timestamps();
    });

    Schema::create('comments', function (Blueprint $table) {
        $table->id();
        $table->foreignId('post_id')->constrained()->cascadeOnDelete();
        $table->string('body');
        $table->timestamps();
    });

    Schema::create('no_ts_comments', function (Blueprint $table) {
        $table->id();
        $table->foreignId('post_id')->constrained()->cascadeOnDelete();
        $table->string('body');
    });

    Schema::create('notes', function (Blueprint $table) {
        $table->id();
        $table->morphs('notable');
        $table->string('content');
        $table->timestamps();
    });

    Schema::create('tags', function (Blueprint $table) {
        $table->id();
        $table->string('name');
    });

    Schema::create('post_tag', function (Blueprint $table) {
        $table->id();
        $table->foreignId('post_id')->constrained()->cascadeOnDelete();
        $table->foreignId('tag_id')->constrained()->cascadeOnDelete();
        $table->integer('sort_order')->nullable();
    });

    $this->persister = new PersistWithRelationships;
});

afterEach(function () {
    Schema::dropIfExists('post_tag');
    Schema::dropIfExists('notes');
    Schema::dropIfExists('no_ts_comments');
    Schema::dropIfExists('comments');
    Schema::dropIfExists('tags');
    Schema::dropIfExists('posts');
});

// --- HasMany Tests ---

it('creates a new parent with hasMany children', function () {
    $post = $this->persister->run(new Post, [
        'title' => 'My Post',
        'comments' => [
            ['body' => 'First comment'],
            ['body' => 'Second comment'],
        ],
    ], [
        'comments' => ['columns' => ['body']],
    ]);

    expect($post->title)->toBe('My Post');
    expect($post->comments)->toHaveCount(2);
    expect($post->comments->pluck('body')->sort()->values()->all())
        ->toBe(['First comment', 'Second comment']);
});

it('updates existing children and adds new ones', function () {
    $post = Post::create(['title' => 'Post']);
    $existing = Comment::create(['post_id' => $post->id, 'body' => 'Old']);

    $result = $this->persister->run($post, [
        'title' => 'Post',
        'comments' => [
            ['id' => $existing->id, 'body' => 'Updated'],
            ['body' => 'Brand new'],
        ],
    ], [
        'comments' => ['columns' => ['body']],
    ]);

    $comments = $result->comments->sortBy('id')->values();
    expect($comments)->toHaveCount(2);
    expect($comments[0]->body)->toBe('Updated');
    expect($comments[1]->body)->toBe('Brand new');
});

it('deletes missing children when deleteMissing is true', function () {
    $post = Post::create(['title' => 'Post']);
    $keep = Comment::create(['post_id' => $post->id, 'body' => 'Keep']);
    Comment::create(['post_id' => $post->id, 'body' => 'Remove']);

    $result = $this->persister->run($post, [
        'comments' => [
            ['id' => $keep->id, 'body' => 'Keep'],
        ],
    ], [
        'comments' => ['columns' => ['body'], 'deleteMissing' => true],
    ]);

    expect($result->comments)->toHaveCount(1);
    expect($result->comments[0]->body)->toBe('Keep');
});

it('does not delete missing children when deleteMissing is false', function () {
    $post = Post::create(['title' => 'Post']);
    Comment::create(['post_id' => $post->id, 'body' => 'Existing']);

    $result = $this->persister->run($post, [
        'comments' => [
            ['body' => 'New one'],
        ],
    ], [
        'comments' => ['columns' => ['body'], 'deleteMissing' => false],
    ]);

    expect($result->comments)->toHaveCount(2);
});

it('does not delete newly inserted rows when deleteMissing is true', function () {
    $post = Post::create(['title' => 'Post']);

    $result = $this->persister->run($post, [
        'comments' => [
            ['body' => 'Brand new 1'],
            ['body' => 'Brand new 2'],
        ],
    ], [
        'comments' => ['columns' => ['body'], 'deleteMissing' => true],
    ]);

    expect($result->comments)->toHaveCount(2);
    expect(Comment::where('post_id', $post->id)->count())->toBe(2);
});

it('deletes old rows but keeps newly inserted rows when deleteMissing is true', function () {
    $post = Post::create(['title' => 'Post']);
    Comment::create(['post_id' => $post->id, 'body' => 'Should be removed']);

    $result = $this->persister->run($post, [
        'comments' => [
            ['body' => 'New child'],
        ],
    ], [
        'comments' => ['columns' => ['body'], 'deleteMissing' => true],
    ]);

    expect($result->comments)->toHaveCount(1);
    expect($result->comments[0]->body)->toBe('New child');
});

it('treats empty hasMany payload as clear when deleteMissing is true', function () {
    $post = Post::create(['title' => 'Post']);
    Comment::create(['post_id' => $post->id, 'body' => 'First']);
    Comment::create(['post_id' => $post->id, 'body' => 'Second']);

    $result = $this->persister->run($post, [
        'comments' => [],
    ], [
        'comments' => ['columns' => ['body'], 'deleteMissing' => true],
    ]);

    expect($result->comments)->toHaveCount(0);
    expect(Comment::where('post_id', $post->id)->count())->toBe(0);
});

it('keeps existing hasMany rows for empty payload when deleteMissing is false', function () {
    $post = Post::create(['title' => 'Post']);
    Comment::create(['post_id' => $post->id, 'body' => 'First']);
    Comment::create(['post_id' => $post->id, 'body' => 'Second']);

    $result = $this->persister->run($post, [
        'comments' => [],
    ], [
        'comments' => ['columns' => ['body'], 'deleteMissing' => false],
    ]);

    expect($result->comments)->toHaveCount(2);
    expect(Comment::where('post_id', $post->id)->count())->toBe(2);
});

// --- Timestamp Tests ---

it('sets timestamps on new children but not created_at on existing', function () {
    $post = Post::create(['title' => 'Post']);
    $comment = Comment::create(['post_id' => $post->id, 'body' => 'Old']);
    $originalCreatedAt = $comment->created_at;

    // Advance time
    $this->travel(5)->minutes();

    $this->persister->run($post, [
        'comments' => [
            ['id' => $comment->id, 'body' => 'Updated'],
            ['body' => 'New'],
        ],
    ], [
        'comments' => ['columns' => ['body']],
    ]);

    $comment->refresh();
    expect($comment->created_at->toDateTimeString())->toBe($originalCreatedAt->toDateTimeString());

    $newComment = Comment::where('body', 'New')->first();
    expect($newComment->created_at)->not->toBeNull();
    expect($newComment->updated_at)->not->toBeNull();
});

it('does not set timestamps on models with timestamps disabled', function () {
    $post = PostWithNoTsComments::create(['title' => 'Post']);

    $result = $this->persister->run($post, [
        'comments' => [
            ['body' => 'No timestamps'],
        ],
    ], [
        'comments' => ['columns' => ['body']],
    ]);

    $comment = NoTimestampComment::first();
    expect($comment->body)->toBe('No timestamps');
});

// --- Ownership Enforcement ---

it('enforces ownership and ignores rows belonging to other parents', function () {
    $post1 = Post::create(['title' => 'Post 1']);
    $post2 = Post::create(['title' => 'Post 2']);
    $foreignComment = Comment::create(['post_id' => $post2->id, 'body' => 'Foreign']);

    $result = $this->persister->run($post1, [
        'comments' => [
            ['id' => $foreignComment->id, 'body' => 'Hijacked'],
            ['body' => 'Legit'],
        ],
    ], [
        'comments' => ['columns' => ['body'], 'enforceOwnership' => true],
    ]);

    // Foreign comment should remain unchanged
    $foreignComment->refresh();
    expect($foreignComment->body)->toBe('Foreign');
    expect($foreignComment->post_id)->toBe($post2->id);

    // Only the legit new comment should exist for post1
    expect($result->comments)->toHaveCount(1);
    expect($result->comments[0]->body)->toBe('Legit');
});

it('allows updating foreign rows when enforceOwnership is false', function () {
    $post1 = Post::create(['title' => 'Post 1']);
    $post2 = Post::create(['title' => 'Post 2']);
    $foreignComment = Comment::create(['post_id' => $post2->id, 'body' => 'Foreign']);

    $this->persister->run($post1, [
        'comments' => [
            ['id' => $foreignComment->id, 'body' => 'Taken'],
        ],
    ], [
        'comments' => ['columns' => ['body'], 'enforceOwnership' => false],
    ]);

    $foreignComment->refresh();
    expect($foreignComment->body)->toBe('Taken');
    expect($foreignComment->post_id)->toBe($post1->id);
});

it('re-parents foreign rows in eloquent mode and keeps deleteMissing behavior', function () {
    $post1 = Post::create(['title' => 'Post 1']);
    $post2 = Post::create(['title' => 'Post 2']);
    $ownedComment = Comment::create(['post_id' => $post1->id, 'body' => 'Owned']);
    $foreignComment = Comment::create(['post_id' => $post2->id, 'body' => 'Foreign']);

    $result = $this->persister->run($post1, [
        'comments' => [
            ['id' => $foreignComment->id, 'body' => 'Taken'],
        ],
    ], [
        'comments' => [
            'columns' => ['body'],
            'enforceOwnership' => false,
            'useEloquent' => true,
            'deleteMissing' => true,
        ],
    ]);

    $foreignComment->refresh();
    expect($foreignComment->body)->toBe('Taken');
    expect($foreignComment->post_id)->toBe($post1->id);

    expect(Comment::query()->whereKey($ownedComment->id)->exists())->toBeFalse();
    expect($result->comments)->toHaveCount(1);
    expect($result->comments[0]->id)->toBe($foreignComment->id);
});

it('enforces ownership in eloquent mode and ignores foreign rows', function () {
    $post1 = Post::create(['title' => 'Post 1']);
    $post2 = Post::create(['title' => 'Post 2']);
    $ownedComment = Comment::create(['post_id' => $post1->id, 'body' => 'Owned']);
    $foreignComment = Comment::create(['post_id' => $post2->id, 'body' => 'Foreign']);

    $result = $this->persister->run($post1, [
        'comments' => [
            ['id' => $foreignComment->id, 'body' => 'Ignored'],
            ['id' => $ownedComment->id, 'body' => 'Updated owned'],
        ],
    ], [
        'comments' => [
            'columns' => ['body'],
            'enforceOwnership' => true,
            'useEloquent' => true,
            'deleteMissing' => true,
        ],
    ]);

    $foreignComment->refresh();
    expect($foreignComment->body)->toBe('Foreign');
    expect($foreignComment->post_id)->toBe($post2->id);

    $ownedComment->refresh();
    expect($ownedComment->body)->toBe('Updated owned');
    expect($result->comments)->toHaveCount(1);
    expect($result->comments[0]->id)->toBe($ownedComment->id);
});

// --- Clear Relationship (null payload) ---

it('clears hasMany when payload is null', function () {
    $post = Post::create(['title' => 'Post']);
    Comment::create(['post_id' => $post->id, 'body' => 'A']);
    Comment::create(['post_id' => $post->id, 'body' => 'B']);

    $result = $this->persister->run($post, [
        'comments' => null,
    ], [
        'comments' => ['columns' => ['body']],
    ]);

    expect($result->comments)->toHaveCount(0);
    expect(Comment::count())->toBe(0);
});

it('clears morphMany when payload is null', function () {
    $post = Post::create(['title' => 'Post']);
    Note::create(['notable_type' => Post::class, 'notable_id' => $post->id, 'content' => 'A']);
    Note::create(['notable_type' => Post::class, 'notable_id' => $post->id, 'content' => 'B']);

    $result = $this->persister->run($post, [
        'notes' => null,
    ], [
        'notes' => ['columns' => ['content']],
    ]);

    expect($result->notes)->toHaveCount(0);
    expect(Note::query()->where('notable_id', $post->id)->count())->toBe(0);
});

// --- MorphMany Tests ---

it('syncs morphMany relationships', function () {
    $post = $this->persister->run(new Post, [
        'title' => 'Post',
        'notes' => [
            ['content' => 'Note 1'],
            ['content' => 'Note 2'],
        ],
    ], [
        'notes' => ['columns' => ['content']],
    ]);

    expect($post->notes)->toHaveCount(2);
    $note = Note::first();
    expect($note->notable_type)->toBe(Post::class);
    expect($note->notable_id)->toBe($post->id);
});

// --- BelongsToMany Tests ---

it('syncs belongsToMany with simple IDs', function () {
    $tag1 = Tag::create(['name' => 'PHP']);
    $tag2 = Tag::create(['name' => 'Laravel']);
    Tag::create(['name' => 'Vue']);

    $post = $this->persister->run(new Post, [
        'title' => 'Post',
        'tags' => [$tag1->id, $tag2->id],
    ], [
        'tags' => [],
    ]);

    expect($post->tags)->toHaveCount(2);
    expect($post->tags->pluck('name')->sort()->values()->all())->toBe(['Laravel', 'PHP']);
});

it('syncs belongsToMany with pivot data', function () {
    $tag = Tag::create(['name' => 'PHP']);

    $post = $this->persister->run(new Post, [
        'title' => 'Post',
        'tags' => [
            ['id' => $tag->id, 'sort_order' => 5],
        ],
    ], [
        'tags' => ['pivot' => ['sort_order']],
    ]);

    expect($post->tags)->toHaveCount(1);
    expect($post->tags[0]->pivot->sort_order)->toBe(5);
});

it('ignores pivot payload unless explicitly allowlisted', function () {
    $tag = Tag::create(['name' => 'PHP']);

    $post = $this->persister->run(new Post, [
        'title' => 'Post',
        'tags' => [
            ['id' => $tag->id, 'sort_order' => 10],
        ],
    ], [
        'tags' => [],
    ]);

    expect($post->tags)->toHaveCount(1);
    expect($post->tags[0]->pivot->sort_order)->toBeNull();
});

it('detaches missing tags when detachMissing is true', function () {
    $tag1 = Tag::create(['name' => 'PHP']);
    $tag2 = Tag::create(['name' => 'Laravel']);
    $post = Post::create(['title' => 'Post']);
    $post->tags()->attach([$tag1->id, $tag2->id]);

    $result = $this->persister->run($post, [
        'tags' => [$tag1->id],
    ], [
        'tags' => ['detachMissing' => true],
    ]);

    expect($result->tags)->toHaveCount(1);
    expect($result->tags[0]->name)->toBe('PHP');
});

it('does not detach missing tags when detachMissing is false', function () {
    $tag1 = Tag::create(['name' => 'PHP']);
    $tag2 = Tag::create(['name' => 'Laravel']);
    $post = Post::create(['title' => 'Post']);
    $post->tags()->attach([$tag1->id, $tag2->id]);

    $result = $this->persister->run($post, [
        'tags' => [$tag1->id],
    ], [
        'tags' => ['detachMissing' => false],
    ]);

    expect($result->tags)->toHaveCount(2);
});

it('syncs belongsToMany object payload without detaching when detachMissing is false', function () {
    $tag1 = Tag::create(['name' => 'PHP']);
    $tag2 = Tag::create(['name' => 'Laravel']);
    $tag3 = Tag::create(['name' => 'Pest']);
    $post = Post::create(['title' => 'Post']);
    $post->tags()->attach([$tag1->id, $tag2->id]);

    $result = $this->persister->run($post, [
        'tags' => [
            ['id' => $tag1->id, 'sort_order' => 7],
            ['id' => $tag3->id, 'sort_order' => 2],
        ],
    ], [
        'tags' => ['detachMissing' => false, 'pivot' => ['sort_order']],
    ]);

    expect($result->tags)->toHaveCount(3);
    expect($result->tags->pluck('id')->sort()->values()->all())
        ->toBe([$tag1->id, $tag2->id, $tag3->id]);

    expect($post->tags()->whereKey($tag1->id)->first()->pivot->sort_order)->toBe(7);
    expect($post->tags()->whereKey($tag3->id)->first()->pivot->sort_order)->toBe(2);
});

it('clears belongsToMany when payload is null', function () {
    $tag = Tag::create(['name' => 'PHP']);
    $post = Post::create(['title' => 'Post']);
    $post->tags()->attach($tag->id);

    $result = $this->persister->run($post, [
        'tags' => null,
    ], [
        'tags' => [],
    ]);

    expect($result->tags)->toHaveCount(0);
});

it('syncs empty belongsToMany array to detach all', function () {
    $tag = Tag::create(['name' => 'PHP']);
    $post = Post::create(['title' => 'Post']);
    $post->tags()->attach($tag->id);

    $result = $this->persister->run($post, [
        'tags' => [],
    ], [
        'tags' => [],
    ]);

    expect($result->tags)->toHaveCount(0);
});

// --- Edge cases ---

it('skips relationship when key is not present in validated data', function () {
    $post = Post::create(['title' => 'Post']);
    Comment::create(['post_id' => $post->id, 'body' => 'Untouched']);

    $result = $this->persister->run($post, [
        'title' => 'Updated title',
        // 'comments' key not present
    ], [
        'comments' => ['columns' => ['body']],
    ]);

    expect($result->title)->toBe('Updated title');
    expect($result->comments)->toHaveCount(1);
    expect($result->comments[0]->body)->toBe('Untouched');
});

it('throws for unsupported relationship types', function () {
    $post = new class extends Model
    {
        protected $table = 'posts';

        protected $guarded = [];

        public function parent()
        {
            return $this->belongsTo(Post::class, 'id');
        }
    };

    $post->title = 'test';
    $post->save();

    $this->persister->run($post, [
        'parent' => [1],
    ], [
        'parent' => [],
    ]);
})->throws(\InvalidArgumentException::class, 'not supported');
