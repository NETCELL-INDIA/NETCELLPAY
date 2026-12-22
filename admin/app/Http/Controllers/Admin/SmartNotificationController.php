<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SmartNotificationService;
use App\Services\UserAppCampaignDispatcher;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SmartNotificationController extends Controller
{
    public function index(Request $request, SmartNotificationService $notifications)
    {
        $campaigns = $notifications->campaignPage($request->only(['status', 'category', 'target_type', 'from', 'to', 'q']));
        $campaigns->getCollection()->transform(function ($row) use ($notifications) {
            $row->audience_label = $notifications->audienceLabel([
                'target_type' => $row->target_type,
                'target_role_id' => $row->target_role_id,
                'audience_filters' => $row->audience_filters ?? null,
            ]);

            return $row;
        });

        return view('admin.extras.smart-notifications', [
            'stats' => $notifications->statistics(),
            'campaigns' => $campaigns,
            'filters' => $request->only(['status', 'category', 'target_type', 'from', 'to', 'q']),
            'schemaReady' => $notifications->schemaReady(),
            'categories' => SmartNotificationService::CATEGORIES + SmartNotificationService::LEGACY_CATEGORIES,
        ]);
    }

    public function show(int $id, SmartNotificationService $notifications)
    {
        $campaign = $notifications->campaign($id);
        if (! $campaign) {
            return redirect()->route('smartNotifications')->with('error', 'That campaign was not found.');
        }

        return view('admin.extras.smart-notification-show', [
            'campaign' => $campaign,
            'recipients' => $notifications->recipientPage($id),
            'breakdown' => $notifications->deliveryBreakdown($id),
            'audience' => $notifications->audienceLabel([
                'target_type' => $campaign->target_type,
                'target_role_id' => $campaign->target_role_id,
                'audience_filters' => $campaign->audience_filters ?? null,
            ]),
        ]);
    }

    public function cancel(int $id, SmartNotificationService $notifications)
    {
        $campaign = $notifications->campaign($id);
        if (! $campaign || ! in_array($campaign->status, ['draft', 'scheduled'], true)) {
            return redirect()->route('smartNotifications')->with('error', 'Only a draft or a scheduled campaign can be cancelled. A notification that was already sent cannot be taken back.');
        }
        DB::table('notification_campaigns')->where('id', $id)->whereIn('status', ['draft', 'scheduled'])->update([
            'status' => 'cancelled',
            'completed_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
        DB::table('notification_campaign_events')->insert([
            'campaign_id' => $id,
            'actor_id' => (int) session('user_id'),
            'action' => 'cancelled',
            'note' => 'cancelled before send',
            'created_at' => Carbon::now(),
        ]);

        return redirect()->route('smartNotificationShow', $id)->with('status', 'Campaign '.$id.' was cancelled. Nothing already delivered can be recalled.');
    }

    public function retry(int $id, SmartNotificationService $notifications, UserAppCampaignDispatcher $dispatcher)
    {
        $adminId = (int) session('user_id');
        $key = 'smart-notification:'.$adminId;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return redirect()->route('smartNotificationShow', $id)->with('error', 'Too many attempts. Wait a minute and try again.');
        }
        $campaign = $notifications->campaign($id);
        if (! $campaign || ! in_array($campaign->status, ['failed', 'partially_failed'], true)) {
            return redirect()->route('smartNotificationShow', $id)->with('error', 'Only failed deliveries can be retried. Successful recipients are not sent again.');
        }
        $pending = (int) DB::table('messages')->where('campaign_id', $id)->whereIn('status', [0, 3])->count();
        if ($pending < 1) {
            return redirect()->route('smartNotificationShow', $id)->with('error', 'There is no failed recipient left to retry.');
        }
        RateLimiter::hit($key, 60);
        $result = $dispatcher->send($id, true);
        if (! $result['ok']) {
            return redirect()->route('smartNotificationShow', $id)->with('error', 'Retry did not start. '.$result['output']);
        }

        return redirect()->route('smartNotificationShow', $id)->with('status', 'Retry started for campaign '.$id.'. Recipients who already received it are skipped.');
    }

    public function edit(int $id, SmartNotificationService $notifications)
    {
        $campaign = $notifications->campaign($id);
        if (! $campaign) {
            return redirect()->route('smartNotifications')->with('error', 'That notification was not found.');
        }

        return view('admin.extras.smart-notification-edit', [
            'campaign' => $campaign,
        ]);
    }

    public function update(Request $request, int $id, SmartNotificationService $notifications)
    {
        $campaign = $notifications->campaign($id);
        if (! $campaign) {
            return redirect()->route('smartNotifications')->with('error', 'That notification was not found.');
        }

        $time = trim((string) $request->input('schedule_time', ''));
        if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $time)) {
            $request->merge(['schedule_time' => substr($time, 0, 5)]);
        }
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'message' => ['required', 'string', 'max:1000'],
            'schedule_date' => ['nullable', 'date'],
            'schedule_time' => ['nullable', 'date_format:H:i'],
        ]);
        $title = trim(preg_replace('/\s+/', ' ', strip_tags((string) $data['title'])) ?? '');
        $message = trim(strip_tags((string) $data['message']));
        if ($title === '' || $message === '') {
            $this->failValidation('title', 'Title and message are required.');
        }

        $update = [
            'title' => $title,
            'message' => $message,
            'updated_at' => Carbon::now(),
        ];
        if (in_array($campaign->status, ['draft', 'scheduled'], true) && (($data['schedule_date'] ?? null) || ($data['schedule_time'] ?? null))) {
            $scheduled = $notifications->normalizeSchedule($data['schedule_date'] ?? null, $data['schedule_time'] ?? null);
            if ($scheduled === null || $scheduled->lte(Carbon::now())) {
                $this->failValidation('schedule_date', 'Choose a future schedule date and time.');
            }
            $update['scheduled_at'] = $scheduled->toDateTimeString();
            $update['status'] = 'scheduled';
        }

        DB::table('notification_campaigns')->where('id', $id)->update($update);
        if (Schema::hasTable('messages') && Schema::hasColumn('messages', 'campaign_id')) {
            DB::table('messages')->where('campaign_id', $id)->update([
                'subject' => $title,
                'content' => $message,
                'updated_at' => Carbon::now(),
            ]);
        }
        DB::table('notification_campaign_events')->insert([
            'campaign_id' => $id,
            'actor_id' => (int) session('user_id'),
            'action' => 'edited',
            'note' => 'title and message updated',
            'created_at' => Carbon::now(),
        ]);

        return redirect()->route('smartNotificationShow', $id)->with('status', 'Notification updated. The alert already shown on a phone cannot be changed. The in-app inbox uses this text.');
    }

    public function destroy(int $id, SmartNotificationService $notifications)
    {
        $campaign = $notifications->campaign($id);
        if (! $campaign) {
            return redirect()->route('smartNotifications')->with('error', 'That notification was not found.');
        }
        if ($campaign->status === 'processing') {
            return redirect()->route('smartNotificationShow', $id)->with('error', 'A notification that is still sending cannot be deleted.');
        }

        DB::transaction(function () use ($id) {
            if (Schema::hasTable('messages') && Schema::hasColumn('messages', 'campaign_id')) {
                DB::table('messages')->where('campaign_id', $id)->delete();
            }
            DB::table('notification_campaign_events')->where('campaign_id', $id)->delete();
            DB::table('notification_campaigns')->where('id', $id)->delete();
        });

        return redirect()->route('smartNotifications')->with('status', 'Notification '.$id.' was deleted. The in-app inbox copy was removed. An alert already shown on a phone cannot be recalled.');
    }

    public function create()
    {
        (new SmartNotificationService())->ensureComposerColumns();
        $states = collect();
        if (Schema::hasTable('states') && (Schema::hasColumn('users', 'state') || Schema::hasColumn('users', 'state_id'))) {
            $states = DB::table('states')->orderBy('state_name')->get(['id', 'state_name']);
        }
        $districts = collect();
        if (Schema::hasColumn('users', 'district')) {
            $districts = DB::table('users')
                ->whereNotNull('district')
                ->where('district', '!=', '')
                ->distinct()
                ->orderBy('district')
                ->limit(400)
                ->pluck('district');
        }

        return view('admin.extras.smart-notification-compose', [
            'categories' => SmartNotificationService::CATEGORIES,
            'states' => $states,
            'districts' => $districts,
            'hasStateFilter' => Schema::hasColumn('users', 'state') || Schema::hasColumn('users', 'state_id'),
            'hasDistrictFilter' => Schema::hasColumn('users', 'district'),
            'hasRegistrationDate' => Schema::hasColumn('users', 'created_at'),
        ]);
    }

    public function preview(Request $request, SmartNotificationService $notifications)
    {
        if (! $notifications->schemaReady()) {
            return redirect()->route('smartNotifications')->with('error', 'The notification tables are not on this database yet. Run the campaign migration before creating a campaign.');
        }
        $input = $this->validated($request, $notifications);
        $summary = $notifications->audienceSummary($input);
        $uuid = (string) Str::uuid();
        $request->session()->put('smart_notification_draft', [
            'uuid' => $uuid,
            'admin_id' => (int) session('user_id'),
            'input' => $input,
            'summary' => $summary,
            'saved_at' => Carbon::now()->toDateTimeString(),
        ]);

        return view('admin.extras.smart-notification-confirm', [
            'draft' => $request->session()->get('smart_notification_draft'),
            'audience' => $notifications->audienceLabel($input),
            'userLabel' => $input['target_type'] === 'user' ? $notifications->userLabel((int) $input['target_user_id']) : null,
            'consentApplies' => $notifications->requiresConsent($input['category']),
            'categoryLabel' => SmartNotificationService::CATEGORIES[$input['category']] ?? $input['category'],
        ]);
    }

    public function confirm(Request $request, SmartNotificationService $notifications, UserAppCampaignDispatcher $dispatcher)
    {
        $adminId = (int) session('user_id');
        $key = 'smart-notification:'.$adminId;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return redirect()->route('smartNotificationCreate')->with('error', 'Too many campaign confirmations. Wait a minute and try again.');
        }

        $draft = $request->session()->get('smart_notification_draft');
        if (! is_array($draft) || (int) ($draft['admin_id'] ?? 0) !== $adminId || (string) ($draft['uuid'] ?? '') === '') {
            return redirect()->route('smartNotificationCreate')->with('error', 'The confirmation expired. Review the campaign again.');
        }
        if (Carbon::parse($draft['saved_at'])->lt(Carbon::now()->subMinutes(15))) {
            $request->session()->forget('smart_notification_draft');

            return redirect()->route('smartNotificationCreate')->with('error', 'The confirmation expired. Review the campaign again.');
        }
        if ((string) $request->input('campaign_uuid') !== (string) $draft['uuid']) {
            return redirect()->route('smartNotificationCreate')->with('error', 'This confirmation does not match the campaign you reviewed.');
        }

        $input = $draft['input'];
        $summary = $notifications->audienceSummary($input);
        if ($summary['eligible'] < 1) {
            return redirect()->route('smartNotificationCreate')->with('error', 'No eligible recipients. The campaign was not created.');
        }

        RateLimiter::hit($key, 60);
        $now = Carbon::now();
        $sendNow = ($input['send_mode'] ?? '') === 'now';
        try {
            $campaignId = DB::transaction(function () use ($draft, $input, $adminId, $now, $sendNow, $summary) {
                $row = [
                    'campaign_uuid' => $draft['uuid'],
                    'title' => $input['title'],
                    'message' => $input['message'],
                    'category' => $input['category'],
                    'image_url' => $input['image_url'],
                    'deep_link' => $input['deep_link'],
                    'priority' => $input['priority'],
                    'expires_at' => $input['expires_at'],
                    'target_type' => $input['target_type'],
                    'target_role_id' => $input['target_role_id'],
                    'target_user_id' => $input['target_user_id'],
                    'status' => $sendNow ? 'processing' : 'scheduled',
                    'scheduled_at' => $sendNow ? null : $input['scheduled_at'],
                    'total_recipients' => 0,
                    'success_count' => 0,
                    'failure_count' => 0,
                    'skipped_count' => 0,
                    'created_by' => $adminId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                foreach ([
                    'campaign_name' => $input['campaign_name'],
                    'short_message' => $input['short_message'],
                    'body_html' => $input['body_html'],
                    'banner_url' => $input['banner_url'],
                    'button_label' => $input['button_label'],
                    'action_url' => $input['action_url'],
                    'audience_filters' => $input['audience_filters'],
                ] as $column => $value) {
                    if (Schema::hasColumn('notification_campaigns', $column)) {
                        $row[$column] = $value;
                    }
                }
                $id = DB::table('notification_campaigns')->insertGetId($row);
                DB::table('notification_campaign_events')->insert([
                    'campaign_id' => $id,
                    'actor_id' => $adminId,
                    'action' => 'created',
                    'note' => 'eligible '.$summary['eligible'],
                    'created_at' => $now,
                ]);

                return $id;
            });
        } catch (\Throwable $e) {
            $duplicate = str_contains($e->getMessage(), 'notification_campaigns_campaign_uuid_unique');

            return redirect()->route('smartNotificationCreate')->with('error', $duplicate
                ? 'This campaign was already submitted.'
                : 'The campaign could not be saved.');
        }

        $request->session()->forget('smart_notification_draft');
        if (! $sendNow) {
            return redirect()->route('smartNotifications')->with('status', 'Campaign '.$campaignId.' is scheduled. It is not sent from this page. A server scheduler still has to pick it up.');
        }

        $result = $dispatcher->send($campaignId);
        if (! $result['ok']) {
            DB::table('notification_campaigns')->where('id', $campaignId)->where('status', 'processing')->update([
                'status' => 'draft',
                'updated_at' => Carbon::now(),
            ]);

            return redirect()->route('smartNotifications')->with('error', 'Campaign '.$campaignId.' was saved as a draft because sending did not start. '.$result['output']);
        }

        $fresh = DB::table('notification_campaigns')->where('id', $campaignId)->first(['status', 'success_count', 'failure_count']);
        $queue = $this->userQueueDriver();
        $message = 'Campaign '.$campaignId.' finished with status '.($fresh->status ?? 'processing').'.';
        if ($queue === 'sync') {
            $message .= ' The user app queue is sync, so this ran in the request and is not a background worker.';
        } else {
            $message .= ' The user app queue is '.$queue.'. Delivery finishes only after that worker runs.';
        }

        return redirect()->route('smartNotifications')->with('status', $message);
    }

    private function validated(Request $request, SmartNotificationService $notifications): array
    {
        foreach (['schedule_time', 'expires_time'] as $timeField) {
            $time = trim((string) $request->input($timeField, ''));
            if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $time)) {
                $request->merge([$timeField => substr($time, 0, 5)]);
            }
        }

        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'campaign_name' => ['nullable', 'string', 'max:120'],
            'message' => ['required', 'string', 'max:1000'],
            'body_html' => ['nullable', 'string', 'max:20000'],
            'category' => ['required', Rule::in(array_keys(SmartNotificationService::CATEGORIES))],
            'image_url' => ['nullable', 'string', 'max:500'],
            'banner_url' => ['nullable', 'string', 'max:500'],
            'image_file' => ['nullable', 'file', 'mimes:jpg,jpeg,png', 'max:1024'],
            'banner_file' => ['nullable', 'file', 'mimes:jpg,jpeg,png', 'max:1024'],
            'button_label' => ['nullable', 'string', 'max:40'],
            'action_url' => ['nullable', 'string', 'max:500'],
            'deep_link' => ['nullable', 'string', 'max:500'],
            'priority' => ['required', Rule::in(['low', 'normal', 'high'])],
            'expires_date' => ['nullable', 'date'],
            'expires_time' => ['nullable', 'date_format:H:i'],
            'audience' => ['required', Rule::in(['all', 'user', 'userid', 'inactive', 'new', 'role:4', 'role:5', 'role:6'])],
            'mobile_number' => ['nullable', 'string', 'max:20'],
            'user_id' => ['nullable', 'integer'],
            'state_id' => ['nullable', 'integer'],
            'district' => ['nullable', 'string', 'max:80'],
            'registered_from' => ['nullable', 'date'],
            'registered_to' => ['nullable', 'date'],
            'send_mode' => ['required', Rule::in(['now', 'schedule'])],
            'schedule_date' => ['nullable', 'date'],
            'schedule_time' => ['nullable', 'date_format:H:i'],
        ]);

        $title = trim(preg_replace('/\s+/', ' ', strip_tags((string) $data['title'])) ?? '');
        $message = trim(strip_tags((string) $data['message']));
        if ($title === '' || $message === '') {
            $this->failValidation('title', 'Title and message are required.');
        }

        $image = $this->campaignImage($request, $notifications, 'image_file', (string) ($data['image_url'] ?? ''), 'image_url');
        $banner = $this->campaignImage($request, $notifications, 'banner_file', (string) ($data['banner_url'] ?? ''), 'banner_url');
        $linkInput = trim((string) ($data['deep_link'] ?? ''));
        $link = $notifications->safeDeepLink($linkInput);
        if ($linkInput !== '' && $link === null) {
            $this->failValidation('deep_link', 'Deep link must be a netcellpay.in https URL, a netcellpay:// link, or a site path.');
        }

        $expires = $notifications->normalizeSchedule($data['expires_date'] ?? null, $data['expires_time'] ?? null);
        if ((($data['expires_date'] ?? null) || ($data['expires_time'] ?? null)) && $expires === null) {
            $this->failValidation('expires_date', 'Enter both an expiry date and time.');
        }
        if ($expires && $expires->lte(Carbon::now())) {
            $this->failValidation('expires_date', 'Expiry must be in the future.');
        }

        $scheduled = null;
        if ($data['send_mode'] === 'schedule') {
            $scheduled = $notifications->normalizeSchedule($data['schedule_date'] ?? null, $data['schedule_time'] ?? null);
            if ($scheduled === null || $scheduled->lte(Carbon::now())) {
                $this->failValidation('schedule_date', 'Choose a future schedule date and time.');
            }
            if ($expires && $scheduled->gte($expires)) {
                $this->failValidation('schedule_date', 'The schedule must be before the expiry.');
            }
        }

        $activity = 'active';
        $targetType = 'all';
        $roleId = null;
        $userId = null;
        if ($data['audience'] === 'user') {
            $targetType = 'user';
            $userId = $notifications->resolveUserIdByMobile((string) ($data['mobile_number'] ?? ''));
            if ($userId === null) {
                $this->failValidation('mobile_number', 'That mobile is not an active retailer, distributor, or other non-admin user.');
            }
        } elseif ($data['audience'] === 'userid') {
            $targetType = 'user';
            $userId = (int) ($data['user_id'] ?? 0);
            $found = DB::table('users')->where('id', $userId)->where('status', 1)->whereNotIn('role_id', [1, 2])->value('id');
            if (! $found) {
                $this->failValidation('user_id', 'That user id is not an active non-admin user.');
            }
        } elseif ($data['audience'] === 'inactive') {
            $activity = 'inactive';
        } elseif ($data['audience'] === 'new') {
            $activity = 'new';
            if (! Schema::hasColumn('users', 'created_at')) {
                $this->failValidation('audience', 'New-registration targeting needs a user registration date, and this database does not have one.');
            }
        } elseif (str_starts_with($data['audience'], 'role:')) {
            $targetType = 'role';
            $roleId = (int) substr($data['audience'], 5);
        }
        $stateId = (int) ($data['state_id'] ?? 0);
        $stateName = '';
        if ($stateId > 0) {
            if (! Schema::hasColumn('users', 'state') && ! Schema::hasColumn('users', 'state_id')) {
                $this->failValidation('state_id', 'Users do not have a state column, so that filter cannot be applied.');
            }
            $stateName = Schema::hasTable('states')
                ? trim((string) DB::table('states')->where('id', $stateId)->value('state_name'))
                : '';
            if ($stateName === '') {
                $this->failValidation('state_id', 'That state was not found.');
            }
        }
        $district = trim((string) ($data['district'] ?? ''));
        if ($district !== '' && ! Schema::hasColumn('users', 'district')) {
            $this->failValidation('district', 'Users do not have a district column, so that filter cannot be applied.');
        }
        $registeredFrom = $data['registered_from'] ?? null;
        $registeredTo = $data['registered_to'] ?? null;
        if (($registeredFrom || $registeredTo) && ! Schema::hasColumn('users', 'created_at')) {
            $this->failValidation('registered_from', 'Registration date filtering is not available on this database.');
        }
        if ($registeredFrom && $registeredTo && $registeredFrom > $registeredTo) {
            $this->failValidation('registered_to', 'The registration end date must be on or after the start date.');
        }
        $button = trim(preg_replace('/\s+/', ' ', strip_tags((string) ($data['button_label'] ?? ''))) ?? '');
        $actionInput = trim((string) ($data['action_url'] ?? ''));
        $action = $actionInput === '' ? null : $notifications->safeHttpsUrl($actionInput);
        if ($actionInput !== '' && $action === null) {
            $this->failValidation('action_url', 'The button URL must be an https address.');
        }
        if ($button !== '' && $action === null) {
            $this->failValidation('action_url', 'Button URL is required when Button label is filled. Use an https address.');
        }
        if ($action !== null && $button === '') {
            $button = 'Open';
        }
        $rich = $notifications->sanitizeRichHtml($data['body_html'] ?? null);
        $filters = json_encode([
            'activity' => $activity,
            'registered_from' => $registeredFrom,
            'registered_to' => $registeredTo,
            'state_id' => $stateId > 0 ? $stateId : null,
            'state' => $stateName !== '' ? $stateName : null,
            'district' => $district !== '' ? $district : null,
        ]);

        return [
            'campaign_name' => trim(strip_tags((string) ($data['campaign_name'] ?? ''))) ?: null,
            'title' => $title,
            'message' => $message,
            'short_message' => $message,
            'body_html' => $rich !== '' ? $rich : null,
            'category' => $data['category'],
            'image_url' => $image !== '' ? $image : null,
            'banner_url' => $banner !== '' ? $banner : null,
            'button_label' => $button !== '' ? $button : null,
            'action_url' => $action,
            'deep_link' => $link,
            'priority' => $data['priority'],
            'expires_at' => $expires ? $expires->toDateTimeString() : null,
            'target_type' => $targetType,
            'target_role_id' => $roleId,
            'target_user_id' => $userId,
            'activity' => $activity,
            'registered_from' => $registeredFrom,
            'registered_to' => $registeredTo,
            'state_id' => $stateId > 0 ? $stateId : null,
            'state' => $stateName !== '' ? $stateName : null,
            'district' => $district !== '' ? $district : null,
            'audience_filters' => $filters,
            'send_mode' => $data['send_mode'],
            'scheduled_at' => $scheduled ? $scheduled->toDateTimeString() : null,
        ];
    }

    private function campaignImage(Request $request, SmartNotificationService $notifications, string $fileField, string $url, string $errorField): string
    {
        $file = $request->file($fileField);
        if ($file) {
            $dir = public_path('smart-notifications');
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            $filename = $fileField.'_'.time().'_'.bin2hex(random_bytes(3)).'.'.strtolower($file->extension() ?: 'jpg');
            $file->move($dir, $filename);
            $base = rtrim((string) env('ADMIN_HOST', ''), '/');
            if ($base === '') {
                $base = rtrim(url('/'), '/');
            }
            $public = $base.'/smart-notifications/'.$filename;
            if (! str_starts_with(strtolower($public), 'https://')) {
                $this->failValidation($errorField, 'Uploaded images can be sent only when this site uses https. Paste an https image URL instead.');
            }

            return $public;
        }
        $url = trim($url);
        if ($url !== '' && $notifications->safeHttpsUrl($url) === null) {
            $this->failValidation($errorField, 'Image URL must be an https address.');
        }

        return $url;
    }

    private function failValidation(string $field, string $message): void
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function userQueueDriver(): string
    {
        $envFile = dirname(base_path()).DIRECTORY_SEPARATOR.'.env';
        if (! is_file($envFile)) {
            return 'unknown';
        }
        $contents = (string) file_get_contents($envFile);
        if (preg_match('/^QUEUE_CONNECTION=(.*)$/m', $contents, $match)) {
            return trim($match[1]) ?: 'sync';
        }

        return 'sync';
    }
}
