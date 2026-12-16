<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PackSwitchController extends Controller
{
    public function denomination()
    {
        $this->ensureTables();

        return view('admin.system.pack-switch', $this->viewData('denomination'));
    }

    public function range()
    {
        $this->ensureTables();

        return view('admin.system.pack-switch', $this->viewData('range'));
    }

    public function fetchAll(Request $post)
    {
        $mode = $this->mode($post);
        $page = max(1, (int) $post->page);
        $limit = (int) $post->limit;
        if ($limit < 1 || $limit > 50) {
            $limit = 10;
        }
        $table = $this->table($mode);
        $start = ($page - 1) * $limit;
        $total = DB::table($table)->count();
        $rows = DB::table($table.' as s')
            ->leftJoin('providers as p', 'p.id', '=', 's.provider_id')
            ->leftJoin('services as sv', 'sv.id', '=', 's.service_id')
            ->leftJoin('apis as a', 'a.id', '=', 's.api_id')
            ->orderByDesc('s.id')
            ->offset($start)
            ->limit($limit)
            ->get([
                's.*',
                'p.provider_name',
                'sv.service_name',
                'a.api_name',
            ]);

        if ($rows->isEmpty()) {
            return '<h4 class="text-center text-secondary my-3">No record found</h4>';
        }

        $html = '<div class="table-responsive"><table class="table table-bordered table-nowrap"><thead><tr>'
            .'<th>ID</th><th>Provider</th><th>Service</th><th>API</th><th>'.($mode === 'range' ? 'From - To' : 'Denomination').'</th><th>Status</th><th>Action</th>'
            .'</tr></thead><tbody>';
        $n = $start + 1;
        foreach ($rows as $row) {
            $badge = (int) $row->status === 1
                ? '<span class="badge rounded-pill text-bg-success">Active</span>'
                : '<span class="badge rounded-pill text-bg-danger">Deactive</span>';
            $rule = $mode === 'range'
                ? $this->money($row->from_amount).' - '.$this->money($row->to_amount)
                : e((string) $row->amounts);
            $html .= '<tr><td>'.$n.'</td><td>'.e((string) ($row->provider_name ?: $row->provider_id)).'</td>'
                .'<td>'.e((string) ($row->service_name ?: $row->service_id)).'</td>'
                .'<td>'.e((string) ($row->api_name ?: $row->api_id)).'</td>'
                .'<td>'.$rule.'</td><td>'.$badge.'</td><td>'
                .'<a id="'.$row->id.'" class="badge text-bg-secondary editDetails"><i class="ri-pencil-fill"></i> Edit</a> '
                .'<a id="'.$row->id.'" class="badge text-bg-danger deleteData"><i class="ri-delete-bin-fill"></i> Delete</a>'
                .'</td></tr>';
            $n++;
        }
        $html .= '</tbody></table></div>';

        return $html.'<p class="text-muted mb-0">Showing '.($start + 1).' to '.($start + $rows->count()).' of '.$total.'</p>';
    }

    public function getData(Request $post)
    {
        $mode = $this->mode($post);
        $row = DB::table($this->table($mode))->where('id', (int) $post->id)->first();
        if (! $row) {
            return ['type' => 'error', 'message' => 'Record not found'];
        }

        return ['type' => 'success', 'message' => 'Get sucessfuly', 'data' => $row];
    }

    public function updateData(Request $post)
    {
        $this->ensureTables();
        $mode = $this->mode($post);
        $editId = (int) $post->edit_id;
        $apiId = (int) $post->api_id;
        $status = (string) $post->status === '1' ? 1 : 0;
        if ($apiId <= 0 || ! in_array((string) $post->status, ['0', '1'], true)) {
            return response()->json(['type' => 'error', 'message' => 'Select an API and status.']);
        }

        if ($editId > 0) {
            $current = DB::table($this->table($mode))->where('id', $editId)->first();
            if (! $current) {
                return response()->json(['type' => 'error', 'message' => 'Record not found']);
            }
            $providerId = (int) $current->provider_id;
            $serviceId = (int) $current->service_id;
        } else {
            $providerId = (int) $post->provider_id;
            $serviceId = (int) $post->service_id;
            if ($providerId <= 0 || $serviceId <= 0) {
                return response()->json(['type' => 'error', 'message' => 'Select a service and operator.']);
            }
        }

        if ($mode === 'denomination') {
            $parsed = $this->parseDenominations((string) $post->amounts);
            if ($parsed['error'] !== '') {
                return response()->json(['type' => 'error', 'message' => $parsed['error']]);
            }
            $clash = $this->denominationClash($providerId, $parsed['list'], $editId);
            if ($clash !== '') {
                return response()->json(['type' => 'error', 'message' => $clash]);
            }
            $payload = [
                'api_id' => $apiId,
                'amounts' => $parsed['stored'],
                'status' => $status,
                'updated_at' => Carbon::now(),
            ];
        } else {
            $from = round((float) $post->from_amount, 2);
            $to = round((float) $post->to_amount, 2);
            if ($from < 1 || $to < $from) {
                return response()->json(['type' => 'error', 'message' => 'From must be at least 1 and To must not be lower than From.']);
            }
            $clash = $this->rangeClash($providerId, $from, $to, $editId);
            if ($clash !== '') {
                return response()->json(['type' => 'error', 'message' => $clash]);
            }
            $payload = [
                'api_id' => $apiId,
                'from_amount' => $from,
                'to_amount' => $to,
                'status' => $status,
                'updated_at' => Carbon::now(),
            ];
        }

        if ($editId > 0) {
            DB::table($this->table($mode))->where('id', $editId)->update($payload);
            $message = 'Update sucessfuly';
        } else {
            $payload['user_id'] = 1;
            $payload['service_id'] = $serviceId;
            $payload['provider_id'] = $providerId;
            $payload['created_at'] = Carbon::now();
            DB::table($this->table($mode))->insert($payload);
            $message = 'Create sucessfuly';
        }

        return response()->json(['type' => 'success', 'message' => $message]);
    }

    public function deleteData(Request $post)
    {
        $deleted = DB::table($this->table($this->mode($post)))->where('id', (int) $post->id)->delete();

        return [
            'type' => $deleted ? 'success' : 'error',
            'message' => $deleted ? 'Delete sucessfuly' : 'Something went wrong!',
        ];
    }

    private function viewData(string $mode): array
    {
        return [
            'mode' => $mode,
            'title' => $mode === 'range' ? 'Amount Wise Range' : 'Denomination Wise Switch',
            'listRoute' => $mode === 'range' ? route('amountRangeSwitchList') : route('denominationWizeSwitchList'),
            'getRoute' => $mode === 'range' ? route('amountRangeSwitchGet') : route('denominationWizeSwitchGet'),
            'saveRoute' => $mode === 'range' ? route('amountRangeSwitchUpdate') : route('denominationWizeSwitchUpdate'),
            'deleteRoute' => $mode === 'range' ? route('amountRangeSwitchDelete') : route('denominationWizeSwitchDelete'),
        ];
    }

    private function mode(Request $post): string
    {
        return (string) $post->mode === 'range' ? 'range' : 'denomination';
    }

    private function table(string $mode): string
    {
        return $mode === 'range' ? 'amount_range_switch' : 'denomination_wize_switch';
    }

    private function money($value): string
    {
        $number = (float) $value;
        $text = rtrim(rtrim(number_format($number, 2, '.', ''), '0'), '.');

        return $text === '' ? '0' : $text;
    }

    private function parseDenominations(string $raw): array
    {
        $parts = preg_split('/\s*,\s*/', trim($raw)) ?: [];
        $values = [];
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            if (str_contains($part, '-') || ! is_numeric($part) || (float) $part < 1) {
                return ['error' => 'Enter exact amounts such as 199,239,299. A range belongs on Amount Wise Range.', 'stored' => '', 'list' => []];
            }
            $values[] = round((float) $part, 2);
        }
        $values = array_values(array_unique($values, SORT_REGULAR));
        if ($values === [] || count($values) > 80) {
            return ['error' => 'Enter between 1 and 80 amounts.', 'stored' => '', 'list' => []];
        }
        sort($values);
        $stored = [];
        foreach ($values as $value) {
            $stored[] = $this->money($value);
        }

        return ['error' => '', 'stored' => implode(',', $stored), 'list' => $values];
    }

    private function denominationClash(int $providerId, array $values, int $editId): string
    {
        $rows = DB::table('denomination_wize_switch')
            ->where('provider_id', $providerId)
            ->where('status', 1)
            ->when($editId > 0, function ($q) use ($editId) {
                $q->where('id', '!=', $editId);
            })
            ->get(['amounts']);
        foreach ($rows as $row) {
            foreach (preg_split('/\s*,\s*/', (string) $row->amounts) ?: [] as $part) {
                if ($part === '' || ! is_numeric($part)) {
                    continue;
                }
                foreach ($values as $value) {
                    if (abs($value - (float) $part) < 0.001) {
                        return $this->money($value).' is already set for this operator.';
                    }
                }
            }
        }

        return '';
    }

    private function rangeClash(int $providerId, float $from, float $to, int $editId): string
    {
        $rows = DB::table('amount_range_switch')
            ->where('provider_id', $providerId)
            ->where('status', 1)
            ->when($editId > 0, function ($q) use ($editId) {
                $q->where('id', '!=', $editId);
            })
            ->get(['from_amount', 'to_amount']);
        foreach ($rows as $row) {
            $otherFrom = (float) $row->from_amount;
            $otherTo = (float) $row->to_amount;
            if ($from <= $otherTo + 0.001 && $otherFrom <= $to + 0.001) {
                return 'This range overlaps '.$this->money($otherFrom).'-'.$this->money($otherTo).'.';
            }
        }

        return '';
    }

    private function ensureTables(): void
    {
        if (! Schema::hasTable('denomination_wize_switch')) {
            Schema::create('denomination_wize_switch', function ($table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->default(1);
                $table->unsignedBigInteger('service_id');
                $table->unsignedBigInteger('provider_id');
                $table->unsignedBigInteger('api_id');
                $table->string('amounts', 1000);
                $table->unsignedTinyInteger('status')->default(1);
                $table->timestamps();
                $table->index(['provider_id', 'status']);
            });
        }
        if (! Schema::hasTable('amount_range_switch')) {
            Schema::create('amount_range_switch', function ($table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->default(1);
                $table->unsignedBigInteger('service_id');
                $table->unsignedBigInteger('provider_id');
                $table->unsignedBigInteger('api_id');
                $table->decimal('from_amount', 12, 2);
                $table->decimal('to_amount', 12, 2);
                $table->unsignedTinyInteger('status')->default(1);
                $table->timestamps();
                $table->index(['provider_id', 'status']);
            });
        }
    }
}
