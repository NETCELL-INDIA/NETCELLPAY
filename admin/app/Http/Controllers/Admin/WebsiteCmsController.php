<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class WebsiteCmsController extends Controller
{
    public const KINDS = [
        'ad' => 'Create Ads',
        'banner' => 'Banner Setting',
        'popup' => 'Popup Master',
    ];

    public const PAGES = [
        'home' => ['name' => 'Home', 'path' => '/', 'editable' => true],
        'about-us' => ['name' => 'About Us', 'path' => '/about-us', 'editable' => true],
        'services' => ['name' => 'Services', 'path' => '/services', 'editable' => true],
        'contact-us' => ['name' => 'Contact Us', 'path' => '/contact-us', 'editable' => true],
        'privacy-policy' => ['name' => 'Privacy Policy', 'path' => '/privacy-policy', 'editable' => true],
        'term-and-condition' => ['name' => 'Terms & Conditions', 'path' => '/term-and-condition', 'editable' => true],
        'refunds' => ['name' => 'Refunds', 'path' => '/refunds', 'editable' => true],
        'users-login' => ['name' => 'User Login', 'path' => '/users/login', 'editable' => false],
    ];

    public static function ensureTable(): void
    {
        try {
            if (Schema::hasTable('website_media')) {
                return;
            }

            Schema::create('website_media', function ($table) {
                $table->id();
                $table->string('kind', 20);
                $table->string('title')->nullable();
                $table->string('image')->nullable();
                $table->string('link_url', 500)->nullable();
                $table->text('body')->nullable();
                $table->unsignedTinyInteger('status')->default(1);
                $table->unsignedInteger('sort_order')->default(0);
                $table->unsignedTinyInteger('deleted_at')->default(0);
                $table->string('audience', 20)->default('both');
                $table->dateTime('starts_at')->nullable();
                $table->dateTime('ends_at')->nullable();
                $table->string('show_mode', 20)->default('session');
                $table->string('button_text', 80)->nullable();
                $table->timestamps();
            });
        } catch (\Throwable $e) {
            \Log::warning('website_media table create failed: '.$e->getMessage());
        }
    }

    public static function ensurePagesTable(): void
    {
        try {
            if (!Schema::hasTable('website_pages')) {
                Schema::create('website_pages', function ($table) {
                    $table->id();
                    $table->string('slug', 64)->unique();
                    $table->string('name');
                    $table->string('path', 120);
                    $table->string('title')->nullable();
                    $table->string('heading')->nullable();
                    $table->longText('body')->nullable();
                    $table->timestamps();
                });
            }
        } catch (\Throwable $e) {
            \Log::warning('website_pages table create failed: '.$e->getMessage());
            return;
        }

        if (!Schema::hasTable('website_pages')) {
            return;
        }

        foreach (self::PAGES as $slug => $meta) {
            if (!($meta['editable'] ?? false)) {
                continue;
            }
            $exists = DB::table('website_pages')->where('slug', $slug)->exists();
            if ($exists) {
                continue;
            }
            DB::table('website_pages')->insert([
                'slug' => $slug,
                'name' => $meta['name'],
                'path' => $meta['path'],
                'title' => $meta['name'],
                'heading' => '',
                'body' => '',
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
        }
    }

    public function ads()
    {
        return $this->mediaPage('ad');
    }

    public function banners()
    {
        return $this->mediaPage('banner');
    }

    public function popups()
    {
        self::ensurePopupColumns();

        return view('admin.website.popups');
    }

    public static function ensurePopupColumns(): void
    {
        self::ensureTable();
        if (!Schema::hasTable('website_media')) {
            return;
        }

        $columns = [
            'audience' => function ($table) {
                $table->string('audience', 20)->default('both');
            },
            'starts_at' => function ($table) {
                $table->dateTime('starts_at')->nullable();
            },
            'ends_at' => function ($table) {
                $table->dateTime('ends_at')->nullable();
            },
            'show_mode' => function ($table) {
                $table->string('show_mode', 20)->default('session');
            },
            'button_text' => function ($table) {
                $table->string('button_text', 80)->nullable();
            },
        ];

        foreach ($columns as $name => $add) {
            if (Schema::hasColumn('website_media', $name)) {
                continue;
            }
            try {
                Schema::table('website_media', $add);
            } catch (\Throwable $e) {
                \Log::warning('website_media column '.$name.' failed: '.$e->getMessage());
            }
        }
    }

    public function popupList()
    {
        self::ensurePopupColumns();
        if (!Schema::hasTable('website_media')) {
            return response()->json(['type' => 'error', 'message' => 'Popup table is not available.', 'rows' => []]);
        }

        $rows = DB::table('website_media')
            ->where('kind', 'popup')
            ->where('deleted_at', '!=', 1)
            ->orderBy('sort_order')
            ->orderByDesc('id')
            ->get()
            ->map(fn ($row) => $this->popupAdminRow($row))
            ->values();

        return response()->json([
            'type' => 'success',
            'rows' => $rows,
            'live' => [
                'website' => $this->livePopupSummary('website', $rows),
                'app' => $this->livePopupSummary('app', $rows),
            ],
        ]);
    }

    public function popupGet(Request $post)
    {
        self::ensurePopupColumns();
        $row = DB::table('website_media')
            ->where('id', $post->id)
            ->where('kind', 'popup')
            ->where('deleted_at', '!=', 1)
            ->first();
        if (!$row) {
            return response()->json(['type' => 'error', 'message' => 'Popup not found.']);
        }

        return response()->json(['type' => 'success', 'data' => $this->popupAdminRow($row)]);
    }

    public function popupSave(Request $post)
    {
        self::ensurePopupColumns();
        if (!Schema::hasTable('website_media')) {
            return response()->json(['type' => 'error', 'message' => 'Popup table is not available.']);
        }

        $editId = (int) $post->edit_id;
        $validator = \Validator::make($post->all(), [
            'title' => 'required|string|max:190',
            'audience' => 'required|in:website,app,both',
            'status' => 'required|in:0,1',
            'show_mode' => 'required|in:session,daily,always',
            'sort_order' => 'nullable|numeric',
            'link_url' => 'nullable|string|max:500',
            'button_text' => 'nullable|string|max:80',
            'body' => 'nullable|string|max:2000',
            'starts_at' => 'nullable|date',
            'ends_at' => 'nullable|date',
            'image' => 'nullable|mimes:jpeg,jpg,png,webp,gif|max:4096',
        ]);
        if ($validator->fails()) {
            return response()->json(['type' => 'error', 'message' => $validator->errors()->first()]);
        }
        if ($post->filled('starts_at') && $post->filled('ends_at') && Carbon::parse($post->ends_at)->lt(Carbon::parse($post->starts_at))) {
            return response()->json(['type' => 'error', 'message' => 'End time must be after the start time.']);
        }

        $link = trim((string) $post->link_url);
        if ($link !== '' && !preg_match('#^(https?://|/)#i', $link)) {
            return response()->json(['type' => 'error', 'message' => 'Link must start with https:// or /']);
        }

        $existing = null;
        if ($editId > 0) {
            $existing = DB::table('website_media')
                ->where('id', $editId)
                ->where('kind', 'popup')
                ->where('deleted_at', '!=', 1)
                ->first();
            if (!$existing) {
                return response()->json(['type' => 'error', 'message' => 'Popup not found.']);
            }
        }

        $removeImage = (int) $post->remove_image === 1;
        $hasNewImage = $post->hasFile('image');
        $keptImage = (!$removeImage && $existing && !empty($existing->image)) ? $existing->image : null;
        $message = trim((string) $post->body);
        if (!$hasNewImage && !$keptImage && $message === '') {
            return response()->json(['type' => 'error', 'message' => 'Add an image, a message, or both.']);
        }

        $payload = [
            'kind' => 'popup',
            'title' => trim((string) $post->title),
            'link_url' => $link,
            'body' => $message,
            'status' => (int) $post->status,
            'sort_order' => (int) ($post->sort_order ?: 0),
            'audience' => (string) $post->audience,
            'show_mode' => (string) $post->show_mode,
            'button_text' => trim((string) $post->button_text),
            'starts_at' => $this->popupDate($post->starts_at),
            'ends_at' => $this->popupDate($post->ends_at),
            'updated_at' => Carbon::now(),
        ];

        if ($hasNewImage) {
            $filename = 'popup_'.time().'_'.bin2hex(random_bytes(3)).'.'.$post->file('image')->extension();
            $post->file('image')->move(website_media_dir(), $filename);
            $payload['image'] = $filename;
        } elseif ($removeImage) {
            $payload['image'] = null;
        }

        if ($editId > 0) {
            DB::table('website_media')->where('id', $editId)->update($payload);

            return response()->json(['type' => 'success', 'message' => 'Popup updated.']);
        }

        $payload['deleted_at'] = 0;
        $payload['created_at'] = Carbon::now();
        if (!isset($payload['image'])) {
            $payload['image'] = null;
        }
        DB::table('website_media')->insert($payload);

        return response()->json(['type' => 'success', 'message' => 'Popup created.']);
    }

    public function popupDelete(Request $post)
    {
        self::ensurePopupColumns();
        $ok = DB::table('website_media')
            ->where('id', $post->id)
            ->where('kind', 'popup')
            ->update(['deleted_at' => 1, 'updated_at' => Carbon::now()]);

        return response()->json([
            'type' => $ok ? 'success' : 'error',
            'message' => $ok ? 'Popup deleted.' : 'Popup not found.',
        ]);
    }

    public function popupToggle(Request $post)
    {
        self::ensurePopupColumns();
        $row = DB::table('website_media')
            ->where('id', $post->id)
            ->where('kind', 'popup')
            ->where('deleted_at', '!=', 1)
            ->first();
        if (!$row) {
            return response()->json(['type' => 'error', 'message' => 'Popup not found.']);
        }

        $status = (int) $row->status === 1 ? 0 : 1;
        DB::table('website_media')->where('id', $row->id)->update([
            'status' => $status,
            'updated_at' => Carbon::now(),
        ]);

        return response()->json([
            'type' => 'success',
            'message' => $status === 1 ? 'Popup is Active.' : 'Popup is Inactive.',
        ]);
    }

    public function popupDuplicate(Request $post)
    {
        self::ensurePopupColumns();
        $row = DB::table('website_media')
            ->where('id', $post->id)
            ->where('kind', 'popup')
            ->where('deleted_at', '!=', 1)
            ->first();
        if (!$row) {
            return response()->json(['type' => 'error', 'message' => 'Popup not found.']);
        }

        DB::table('website_media')->insert([
            'kind' => 'popup',
            'title' => mb_substr(trim((string) $row->title).' (Copy)', 0, 190),
            'image' => $row->image,
            'link_url' => $row->link_url,
            'body' => $row->body,
            'status' => 0,
            'sort_order' => (int) ($row->sort_order ?? 0),
            'deleted_at' => 0,
            'audience' => $row->audience ?? 'both',
            'starts_at' => $row->starts_at ?? null,
            'ends_at' => $row->ends_at ?? null,
            'show_mode' => $row->show_mode ?? 'session',
            'button_text' => $row->button_text ?? null,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        return response()->json(['type' => 'success', 'message' => 'Copy created as Inactive. Edit it, then turn it Active.']);
    }

    public function pages()
    {
        self::ensurePagesTable();
        $company = $this->company();
        $domain = trim((string) ($company->domain ?? ''));
        $siteBase = $domain === ''
            ? rtrim((string) env('USER_HOST', ''), '/')
            : (preg_match('#^https?://#i', $domain) ? rtrim($domain, '/') : 'https://'.ltrim($domain, '/'));
        if ($siteBase === '') {
            $siteBase = rtrim((string) config('app.url'), '/');
        }

        $saved = Schema::hasTable('website_pages')
            ? DB::table('website_pages')->get()->keyBy('slug')
            : collect();
        $pages = [];
        foreach (self::PAGES as $slug => $meta) {
            $row = $saved[$slug] ?? null;
            $pages[] = [
                'slug' => $slug,
                'name' => $meta['name'],
                'path' => $meta['path'],
                'editable' => (bool) ($meta['editable'] ?? false),
                'title' => $row->title ?? $meta['name'],
            ];
        }

        return view('admin.website.pages', [
            'company' => $company,
            'siteBase' => $siteBase,
            'pages' => $pages,
        ]);
    }

    public function pageGet(Request $post)
    {
        self::ensurePagesTable();
        $slug = (string) $post->slug;
        if (!isset(self::PAGES[$slug]) || empty(self::PAGES[$slug]['editable'])) {
            return response()->json(['type' => 'error', 'message' => 'This page cannot be edited.']);
        }

        $row = Schema::hasTable('website_pages')
            ? DB::table('website_pages')->where('slug', $slug)->first()
            : null;
        if (!$row) {
            return response()->json(['type' => 'error', 'message' => 'Page not found.']);
        }

        return response()->json(['type' => 'success', 'data' => $row]);
    }

    public function pageSave(Request $post)
    {
        self::ensurePagesTable();
        if (!Schema::hasTable('website_pages')) {
            return response()->json(['type' => 'error', 'message' => 'Pages table is not available. Run migrations on the server.']);
        }
        $slug = (string) $post->slug;
        if (!isset(self::PAGES[$slug]) || empty(self::PAGES[$slug]['editable'])) {
            return response()->json(['type' => 'error', 'message' => 'This page cannot be edited.']);
        }

        $validator = \Validator::make($post->all(), [
            'title' => 'required|string|max:190',
            'heading' => 'nullable|string|max:190',
            'body' => 'nullable|string',
        ]);
        if ($validator->fails()) {
            return response()->json(['type' => 'error', 'message' => $validator->errors()->first()]);
        }

        DB::table('website_pages')->updateOrInsert(
            ['slug' => $slug],
            [
                'name' => self::PAGES[$slug]['name'],
                'path' => self::PAGES[$slug]['path'],
                'title' => $post->title,
                'heading' => $post->heading,
                'body' => (string) $post->body,
                'updated_at' => Carbon::now(),
            ]
        );

        return response()->json(['type' => 'success', 'message' => 'Page saved. It will show on the user website.']);
    }

    public function setting()
    {
        return view('admin.website.setting', ['company' => $this->company()]);
    }

    public function policy()
    {
        return view('admin.website.policy', ['company' => $this->company()]);
    }

    public function saveSetting(Request $post)
    {
        $company = $this->company();
        if (!$company) {
            return response()->json(['type' => 'error', 'message' => 'Company profile not found.']);
        }

        $validator = \Validator::make($post->all(), [
            'company_name' => 'required|string|max:190',
            'support_number' => 'nullable|string|max:30',
            'support_email' => 'nullable|email|max:190',
            'company_address' => 'nullable|string',
            'meta_kewords' => 'nullable|string',
            'header_value' => 'nullable|string',
            'footer_value' => 'nullable|string',
        ]);
        if ($validator->fails()) {
            return response()->json(['type' => 'error', 'message' => $validator->errors()->first()]);
        }

        DB::table('companies')->where('id', $company->id)->update([
            'company_name' => $post->company_name,
            'support_number' => $post->support_number,
            'support_email' => $post->support_email,
            'company_address' => $post->company_address,
            'meta_kewords' => $post->meta_kewords,
            'header_value' => $post->header_value,
            'footer_value' => $post->footer_value,
            'updated_at' => Carbon::now(),
        ]);

        return response()->json(['type' => 'success', 'message' => 'Website setting saved.']);
    }

    public function savePolicy(Request $post)
    {
        $company = $this->company();
        if (!$company) {
            return response()->json(['type' => 'error', 'message' => 'Company profile not found.']);
        }

        DB::table('companies')->where('id', $company->id)->update([
            'privacy_policy' => (string) $post->privacy_policy,
            'terms_and_conditions' => (string) $post->terms_and_conditions,
            'refund_policy' => (string) $post->refund_policy,
            'updated_at' => Carbon::now(),
        ]);

        return response()->json(['type' => 'success', 'message' => 'Web policy saved.']);
    }

    public function mediaList(Request $post)
    {
        self::ensureTable();
        if (!Schema::hasTable('website_media')) {
            return '<h4 class="text-center text-secondary my-3">No record found</h4>';
        }
        $kind = $this->validKind($post->kind);
        $list = DB::table('website_media')
            ->where('kind', $kind)
            ->where('deleted_at', '!=', 1)
            ->orderBy('sort_order')
            ->orderByDesc('id')
            ->get();

        if ($list->isEmpty()) {
            return '<h4 class="text-center text-secondary my-3">No record found</h4>';
        }

        $html = '<table id="scroll-vertical" class="table table-bordered dt-responsive nowrap align-middle" style="width:100%">
            <thead><tr><th>ID</th><th>Title</th><th>Image</th><th>Link</th><th>Status</th><th>Action</th></tr></thead><tbody>';
        $i = 1;
        foreach ($list as $row) {
            $img = $row->image ? '<img src="'.e(website_media_admin_url($row->image)).'" style="height:80px;width:140px;object-fit:cover;border-radius:8px">' : '-';
            $status = ((int) $row->status === 1) ? '<span class="badge bg-success">Active</span>' : '<span class="badge bg-secondary">Inactive</span>';
            $html .= '<tr>
                <td>'.$i.'</td>
                <td>'.e($row->title).'</td>
                <td>'.$img.'</td>
                <td>'.e($row->link_url).'</td>
                <td>'.$status.'</td>
                <td>
                    <a href="javascript:void(0)" id="'.$row->id.'" class="badge text-bg-info editData">Edit</a>
                    <a href="javascript:void(0)" id="'.$row->id.'" class="badge text-bg-danger deleteData">Delete</a>
                </td>
            </tr>';
            $i++;
        }

        return $html.'</tbody></table>';
    }

    public function mediaGet(Request $post)
    {
        self::ensureTable();
        $row = DB::table('website_media')->where('id', $post->id)->where('deleted_at', '!=', 1)->first();
        if (!$row) {
            return response()->json(['type' => 'error', 'message' => 'Record not found.']);
        }

        return response()->json(['type' => 'success', 'data' => $row]);
    }

    public function mediaSave(Request $post)
    {
        self::ensureTable();
        if (!Schema::hasTable('website_media')) {
            return response()->json(['type' => 'error', 'message' => 'Media table is not available. Run migrations on the server.']);
        }
        $kind = $this->validKind($post->kind);
        $rules = [
            'title' => 'required|string|max:190',
            'status' => 'required|in:0,1',
            'sort_order' => 'nullable|numeric',
            'link_url' => 'nullable|string|max:500',
            'body' => 'nullable|string',
        ];
        if ((int) $post->edit_id === 0) {
            $rules['image'] = 'required|mimes:jpeg,jpg,png,webp,gif|max:4096';
        } else {
            $rules['image'] = 'nullable|mimes:jpeg,jpg,png,webp,gif|max:4096';
        }

        $validator = \Validator::make($post->all(), $rules);
        if ($validator->fails()) {
            return response()->json(['type' => 'error', 'message' => $validator->errors()->first()]);
        }

        $payload = [
            'kind' => $kind,
            'title' => $post->title,
            'link_url' => $post->link_url,
            'body' => $post->body,
            'status' => (int) $post->status,
            'sort_order' => (int) ($post->sort_order ?: 0),
            'updated_at' => Carbon::now(),
        ];

        if ($post->hasFile('image')) {
            $filename = $kind.'_'.time().'.'.$post->file('image')->extension();
            $post->file('image')->move(website_media_dir(), $filename);
            $payload['image'] = $filename;
        }

        if ((int) $post->edit_id > 0) {
            DB::table('website_media')->where('id', $post->edit_id)->update($payload);
            return response()->json(['type' => 'success', 'message' => 'Updated successfully.']);
        }

        $payload['deleted_at'] = 0;
        $payload['created_at'] = Carbon::now();
        DB::table('website_media')->insert($payload);

        return response()->json(['type' => 'success', 'message' => 'Created successfully.']);
    }

    public function mediaDelete(Request $post)
    {
        self::ensureTable();
        $ok = DB::table('website_media')->where('id', $post->id)->update(['deleted_at' => 1, 'updated_at' => Carbon::now()]);

        return response()->json([
            'type' => $ok ? 'success' : 'error',
            'message' => $ok ? 'Deleted successfully.' : 'Something went wrong.',
        ]);
    }

    public function showImage(string $filename)
    {
        $filename = basename($filename);
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($filename === '' || !in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
            abort(404);
        }

        $path = website_media_disk_path($filename);
        if (!$path) {
            abort(404);
        }

        return response()->file($path);
    }

    private function mediaPage(string $kind)
    {
        self::ensureTable();

        return view('admin.website.media', [
            'kind' => $kind,
            'title' => self::KINDS[$kind],
        ]);
    }

    private function validKind($kind): string
    {
        $kind = (string) $kind;

        return array_key_exists($kind, self::KINDS) ? $kind : 'ad';
    }

    private function popupAdminRow(object $row): array
    {
        $audienceValue = isset($row->audience) ? (string) $row->audience : 'both';
        $showModeValue = isset($row->show_mode) ? (string) $row->show_mode : 'session';
        $audience = in_array($audienceValue, ['website', 'app', 'both'], true) ? $audienceValue : 'both';
        $showMode = in_array($showModeValue, ['session', 'daily', 'always'], true) ? $showModeValue : 'session';
        $image = !empty($row->image) ? website_media_admin_url($row->image) : null;

        return [
            'id' => (int) $row->id,
            'title' => (string) ($row->title ?? ''),
            'body' => (string) ($row->body ?? ''),
            'image' => (string) ($row->image ?? ''),
            'image_url' => $image,
            'link_url' => (string) ($row->link_url ?? ''),
            'button_text' => isset($row->button_text) ? (string) $row->button_text : '',
            'audience' => $audience,
            'status' => (int) ($row->status ?? 0),
            'sort_order' => (int) ($row->sort_order ?? 0),
            'show_mode' => $showMode,
            'starts_at' => $this->popupInputDate($row->starts_at ?? null),
            'ends_at' => $this->popupInputDate($row->ends_at ?? null),
            'state' => $this->popupState($row),
        ];
    }

    private function popupState(object $row): string
    {
        if ((int) ($row->status ?? 0) !== 1) {
            return 'inactive';
        }
        $now = Carbon::now();
        if (!empty($row->starts_at ?? null) && Carbon::parse($row->starts_at)->gt($now)) {
            return 'scheduled';
        }
        if (!empty($row->ends_at ?? null) && Carbon::parse($row->ends_at)->lt($now)) {
            return 'expired';
        }

        return 'live';
    }

    private function livePopupSummary(string $channel, $rows): ?array
    {
        foreach ($rows as $row) {
            if (($row['state'] ?? '') !== 'live') {
                continue;
            }
            $audience = $row['audience'] ?? 'both';
            if ($audience !== 'both' && $audience !== $channel) {
                continue;
            }
            if (($row['image_url'] ?? '') === '' && trim((string) ($row['body'] ?? '')) === '' && trim((string) ($row['title'] ?? '')) === '') {
                continue;
            }

            return [
                'id' => $row['id'],
                'title' => $row['title'],
            ];
        }

        return null;
    }

    private function popupDate($value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        return Carbon::parse($value)->format('Y-m-d H:i:s');
    }

    private function popupInputDate($value): string
    {
        if (empty($value)) {
            return '';
        }

        return Carbon::parse($value)->format('Y-m-d\TH:i');
    }

    private function company()
    {
        $query = DB::table('companies');
        if (Schema::hasColumn('companies', 'deleted_at')) {
            $query->where('deleted_at', '!=', 1);
        }

        return $query->orderBy('id')->first();
    }
}
