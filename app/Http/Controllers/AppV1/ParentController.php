<?php

namespace App\Http\Controllers\AppV1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Redirect;
use Validator;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use DateTime;
use Session;
use DataTables;
use Illuminate\Support\Facades\Mail;
use App\Mail\SendEmail;
class ParentController extends Controller
{


    public function fetchAll(Request $post)
    {
        $rules = array(
            'page' => 'required|numeric',
            'limit' => 'required|numeric',
            'user_id' => 'numeric',
            'role_id' => 'numeric',
            'parent_id' => 'numeric',
            'min_wallet' => 'numeric',
            'max_wallet' => 'numeric',
            'status' => 'required',
            'kyc_status' => 'required',
        );

        $validator = \Validator::make($post->all(), array_reverse($rules));
        if ($validator->fails()) {
            foreach ($validator->errors()->messages() as $key => $value) {
                $error = $value[0];
            }
            return response()->json(array(
                'type' => 'error',  
                'message' => $error
            ));
        }


        


        $query = DB::table('users')->where('deleted_at', '!=' , 1);


        if($post->s_user_id != 0){
            $query->where('id', $post->s_user_id);
        }

        if($post->max_wallet != 0){
            $query->whereBetween('wallet_balance', [round($post->min_wallet,2),round($post->max_wallet,2)]);
        }


        if($post->role_id == 0){
            $query->where('role_id', '!=' , 1);
        }else{
            $query->where('role_id', '!=' , 1)->where('role_id', $post->role_id);
        }

        if($post->parent_id != 0){
            $query->where('parent_id', $post->parent_id);
        }

        if($post->status !="All"){
            $query->where('status', $post->status);
        }

        if($post->kyc_status !="All"){
            $query->where('kyc_status', $post->kyc_status);
        }

        if($post->page){
            $page = $post->page; 
        }else{
            $page = 1; 
        }

        if($post->limit){
            if($post->limit <= 50){
                $limit = $post->limit; 
            }else{
                $limit = 10;  
            }
        }else{
            $limit = 10;
        }
        $limit = 300;
        $start= ($page-1) * $limit;
        $total_row = $query->where('parent_id', $post->user_id)->get();
        //return $total_row;
        $total_row_count = $total_row->count();
        $total_pages = ceil($total_row_count / $limit);
        $list = $query->where('parent_id', $post->user_id)->orderBy('id', 'DESC')
        ->offset($start)
        ->limit($limit)
        ->get(['id','first_name','middle_name','last_name','outlet_name','email_address','mobile_number','wallet_balance','city','parent_id','role_id','status']);
        $list_count = $list->count();
        $list->each(function ($row) {
            $this->hideRepeatedName($row);
        });
        return response()->json(array(
            'type' => 'success',  
            'message' => "Fetch Successfully",
            'data' => $list
        ));
    }


    public function userlistUpdate(Request $post)
    {
           
        $rules = array(
            'outlet_name'  => 'required|string|max:70',
            'first_name'  => 'required|string|max:70',
            'middle_name'  => 'nullable|string|max:70',
            'last_name'  => 'nullable|string|max:70',
            'date_of_birth'  => 'required',
            'mobile_number' => 'required|unique:users,mobile_number|digits:10',
            'email_address' => 'required|email|unique:users,email_address',
            'gender'  => 'required|string|max:70',
            'flat_door_no'  => '',
            'road_street'  => '',
            'area_locality'  => 'required',
            'city'  => 'required',
            'state'  => 'required',
            'district'  => 'required',
            'bank_account_number'  => 'required|numeric|min:8',
            'branch_name'  => 'required',
            'ifsc_code'  => 'required',
            'bank_account_type'  => 'required',
            'status' => 'required|numeric|digits:1',
        );

        $validator = \Validator::make($post->all(), array_reverse($rules));
        if ($validator->fails()) {
            foreach ($validator->errors()->messages() as $key => $value) {
                $error = $value[0];
            }
            return response()->json(array(
                'type' => 'error',  
                'message' => $error
            ));
        }

        //echo "<pre>";print_r($post->all());die;
        if($post->edit_id==0){
            $user_f = DB::table('users')->where('id', $post->user_id)->first();
            $requestedRole = (int) $post->role_id;
            if($user_f->role_id == 4){
                $role_id = in_array($requestedRole, [5, 6], true) ? $requestedRole : 6;
            }else if($user_f->role_id == 5){
                $role_id = 6;
            }else{
                $data['type'] = 'error';
                $data['message'] = "Not Alowed Role Id Permission.";
                return $data;
            }

            $firstName = trim((string) $post->first_name);
            $middleName = trim((string) ($post->middle_name ?? ''));
            if ($middleName === '-' || strcasecmp($middleName, 'na') === 0 || strcasecmp($middleName, $firstName) === 0) {
                $middleName = '';
            }
            $lastName = trim((string) ($post->last_name ?? ''));
            if ($lastName === '' || $lastName === '-' || strcasecmp($lastName, 'na') === 0 || strcasecmp($lastName, $firstName) === 0) {
                $lastName = '';
            }

            $profilePic = "avatar-2.png";

            try {
                $g_pass = \helpers::passwordFromMobile($post->mobile_number);
                $password = Hash::make($g_pass);
                $t_pin = \helpers::normalizeUserPin(random_int(0, 9999));
                $update = DB::table('users')->insert([
                    'parent_id'  => $post->user_id,
                    'role_id'  => $role_id,
                    'scheme_id'  => $user_f->scheme_id,
                    'outlet_name'  => $post->outlet_name,
                    'first_name'  => $firstName,
                    'middle_name'  => $middleName,
                    'last_name'  => $lastName,
                    'date_of_birth'  => $post->date_of_birth,
                    'mobile_number' => $post->mobile_number,
                    'email_address' => $post->email_address,
                    'password' => $password,
                    't_pin' => $t_pin,
                    'login_type'  => "OTP",
                    'gender'  => $post->gender,
                    'flat_door_no'  => $post->flat_door_no,
                    'road_street'  => $post->road_street,
                    'area_locality'  => $post->area_locality,
                    'city'  => $post->city,
                    'state'  => $post->state,
                    'register_by'  => $user_f->mobile_number,
                    'district'  => $post->district,
                    'minium_balance'  => 0,
                    'kyc_status'  => "Pending",
                    'bank_account_number'  => $post->bank_account_number,
                    'branch_name'  => $post->branch_name,
                    'ifsc_code'  => $post->ifsc_code,
                    'bank_account_type'  => $post->bank_account_type,
                    'ip_address'  => '',
                    'callback_url'  => '',
                    'profile_pic' => $profilePic,
                    'status' => $post->status,
                    'created_at' => Carbon::now(),
                    'updated_at' => Carbon::now()
                ]);
                ////Send Whatsapp Message Start
                $user_data = DB::table('users')->where('mobile_number', $post->mobile_number)->first();
                $slug = 'create_user';
                $sms_tmp = DB::table('sms_templates')->where('slug', $slug)->first(['template_id','content','status']);
                if ($sms_tmp && ! empty($sms_tmp->content) && $user_data) {
                    $content = $sms_tmp->content;
                    $content = str_replace('{NAME}', '' . $user_data->first_name . '', $content);
                    $content = str_replace('{MOBILE}', '' . $user_data->mobile_number . '', $content);
                    $content = str_replace('{PASSWORD}', '' . $g_pass . '', $content);
                    $content = str_replace('{PIN}', '' . $t_pin . '', $content);
                    if (\helpers::whatsappEnabled($slug, $sms_tmp)) {
                        $msg_data = [
                            'mobile_number' => $post->mobile_number,
                            'content' => $content,
                            'template_id' => $sms_tmp->template_id,
                            'slug' => $slug,
                        ];
                        \helpers::sendWhatasappMsg($msg_data);
                    }
                }
                ////Send Whatsapp Message End
                ////Send Email Start
                $host = (string) (request()->getHost() ?: ($_SERVER['HTTP_HOST'] ?? ''));
                $company = DB::table('companies')->where('status', '1')->where('domain', $host)->first();
                $company = $company ?: DB::table('companies')->where('status', '1')->first();
                if ($company && (int) ($company->email_message ?? 0) === 1 && $user_data && ! empty($user_data->email_address)) {
                    $email_tmp = DB::table('email_templates')->where('slug', $slug)->first(['subject','content','status']);
                    if ($email_tmp && ! empty($email_tmp->content)) {
                        $content_email = $email_tmp->content;
                        $content_email = str_replace('{NAME}', '' . $user_data->first_name . '', $content_email);
                        $content_email = str_replace('{MOBILE}', '' . $user_data->mobile_number . '', $content_email);
                        $content_email = str_replace('{PASSWORD}', '' . $g_pass . '', $content_email);
                        $content_email = str_replace('{PIN}', '' . $t_pin . '', $content_email);
                        Mail::to(strtolower($user_data->email_address))->queue(new SendEmail($email_tmp->subject, $content_email));
                    }
                }
                ////Send Email End
                try {
                    \App\Services\SystemSettingService::creditReferral((int) $post->user_id, (int) $user_data->id);
                } catch (\Throwable $e) {
                }
                return response()->json(array(
                    'type' => "success",  
                    'message' => "Register sucessfuly.Login Details send email,whatsapp & sms"
                ));
            } catch (\Exception $e) {
                $data['type'] = 'error';
                $data['message'] =  $e->getMessage();
                return $data;
            }
        }else{
            $data['type'] = 'error';
            $data['message'] = "Not Alowed Edit Permission.";
            return $data;
        }
        if($update){
            $data['type'] = 'success';
            $data['message'] =  $message;
        } else {
            $data['type'] = 'error';
            $data['message'] = "Something went wrong!";
        }
        return $data;
    }



    public function fundUpdate(Request $post)
    {
        $rules = array(
            'id'  => 'required|numeric',
            'type'  => 'required|in:Transfer',
            'amount' => 'required|numeric|gt:0',
            'remark' => 'required|max:50|string',
        );

        $validator = \Validator::make($post->all(), array_reverse($rules));
        if ($validator->fails()) {
            foreach ($validator->errors()->messages() as $key => $value) {
                $error = $value[0];
            }
            return response()->json(array(
                'type' => 'error',  
                'message' => $error
            ));
        }
        $user = DB::table('users')->where('id', $post->user_id)->first();
        $fundBlock = \App\Services\SystemSettingService::fundTransferMessage($user, $post->amount, $post->id);
        if ($fundBlock) {
            return response()->json(array(
                'type' => 'error',
                'message' => $fundBlock
            ));
        }

        return response()->json(\helpers::transferFundToDownline(
            (int) $post->user_id,
            (int) $post->id,
            (float) $post->amount,
            (string) $post->remark
        ));
    }


    public function userListSearchUser(Request $post)
    {
        $user = collect();
        if ($post->filled('mobile_number')) {
            $user = DB::table('users')
                ->where('deleted_at', '!=', 1)
                ->where('mobile_number', 'LIKE', '%'.$post->mobile_number.'%')
                ->where('parent_id', $post->user_id)
                ->get(['id', 'first_name', 'middle_name', 'last_name', 'outlet_name', 'email_address', 'mobile_number', 'wallet_balance', 'city', 'parent_id', 'role_id', 'status']);
            $user->each(function ($row) {
                $this->hideRepeatedName($row);
            });
        }

        return response()->json([
            'users' => $user,
        ]);
    }

    public function userListSearchUserName(Request $post)
    {
        $user = collect();
        if ($post->filled('mobile_number')) {
            $user = DB::table('users')
                ->where('deleted_at', '!=', 1)
                ->where('parent_id', $post->user_id)
                ->where(function ($query) use ($post) {
                    $query->where('first_name', 'LIKE', '%'.$post->mobile_number.'%');
                    $query->orWhere('outlet_name', 'LIKE', '%'.$post->mobile_number.'%');
                    $query->orWhere('mobile_number', 'LIKE', '%'.$post->mobile_number.'%');
                })
                ->get(['id', 'first_name', 'middle_name', 'last_name', 'outlet_name', 'email_address', 'mobile_number', 'wallet_balance', 'city', 'parent_id', 'role_id', 'status']);
            $user->each(function ($row) {
                $this->hideRepeatedName($row);
            });
        }

        return response()->json([
            'users' => $user,
        ]);
    }


    public function bankList(Request $post)
    {
        $banks = \helpers::depositBankDetails();
        $own = DB::table('banks')
            ->where('deleted_at', '!=', 1)
            ->where('user_id', (int) $post->user_id)
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return response()->json([
            'type' => 'success',
            'message' => 'Fetch Successfully',
            'data' => $banks,
            'banks' => $banks,
            'bank_details' => $banks,
            'my_banks' => $own,
        ]);
    }


    public static function userIsMasterDistributor(int $roleId, ?string $roleName): bool
    {
        $name = trim((string) $roleName);
        if ($name !== '') {
            return strcasecmp($name, 'Master Distributor') === 0;
        }

        return $roleId === 4;
    }

    public function khata(Request $post)
    {
        if (empty($post->all()) || (! $post->filled('login_key') && $post->getContent())) {
            $json = json_decode((string) $post->getContent(), true);
            if (is_array($json)) {
                $post->merge($json);
            }
        }

        $user = $this->authenticatedMasterDistributor($post);
        if (! $user) {
            return response()->json([
                'type' => 'error',
                'message' => 'Khata is available only for Master Distributor.',
            ], 403);
        }

        try {
            $this->ensureAppKhata();
        } catch (\Throwable $e) {
            \Log::error('Khata table failed: '.$e->getMessage());

            return response()->json([
                'type' => 'error',
                'message' => 'Khata is not available right now.',
            ], 200);
        }
        $userId = (int) $user->id;
        if ($post->exists('book')) {
            $raw = $post->input('book');
            if (is_array($raw)) {
                $decoded = $raw;
            } else {
                $decoded = json_decode((string) $raw, true);
            }
            if (! is_array($decoded)) {
                return response()->json([
                    'type' => 'error',
                    'message' => 'Invalid khata',
                ]);
            }
            $stored = json_encode($decoded);
            if (! is_string($stored) || strlen($stored) > 500000) {
                return response()->json([
                    'type' => 'error',
                    'message' => 'Khata is too large',
                ]);
            }
            $now = Carbon::now();
            try {
                $exists = DB::table('app_khata_books')->where('user_id', $userId)->exists();
                if ($exists) {
                    DB::table('app_khata_books')->where('user_id', $userId)->update([
                        'book' => $stored,
                        'updated_at' => $now,
                    ]);
                } else {
                    DB::table('app_khata_books')->insert([
                        'user_id' => $userId,
                        'book' => $stored,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            } catch (\Throwable $e) {
                \Log::error('Khata save failed: '.$e->getMessage());

                return response()->json([
                    'type' => 'error',
                    'message' => 'Khata could not be saved.',
                ], 200);
            }
        }

        try {
            $row = DB::table('app_khata_books')->where('user_id', $userId)->first();
        } catch (\Throwable $e) {
            \Log::error('Khata read failed: '.$e->getMessage());

            return response()->json([
                'type' => 'error',
                'message' => 'Khata is not available right now.',
            ], 200);
        }
        $book = [];
        if ($row && ! empty($row->book)) {
            $parsed = json_decode($row->book, true);
            if (is_array($parsed)) {
                $book = $parsed;
            }
        }

        return response()->json([
            'type' => 'success',
            'message' => 'Khata saved',
            'data' => $book,
        ]);
    }

    private function authenticatedMasterDistributor(Request $post): ?object
    {
        $loginKey = trim((string) $post->input('login_key'));
        if ($loginKey === '') {
            return null;
        }

        $user = DB::table('users')->where('login_key', $loginKey)->first();
        if (! $user) {
            return null;
        }

        $roleName = '';
        try {
            if (Schema::hasTable('roles')) {
                $roleName = (string) DB::table('roles')->where('id', (int) $user->role_id)->value('role_name');
            }
        } catch (\Throwable $e) {
            $roleName = '';
        }

        if (! self::userIsMasterDistributor((int) $user->role_id, $roleName)) {
            return null;
        }

        return $user;
    }

    private function ensureAppKhata(): void
    {
        if (Schema::hasTable('app_khata_books')) {
            return;
        }
        Schema::create('app_khata_books', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->unique();
            $table->longText('book');
            $table->timestamps();
        });
    }

    private function hideRepeatedName($row): void
    {
        $first = trim((string) ($row->first_name ?? ''));
        $middle = trim((string) ($row->middle_name ?? ''));
        $last = trim((string) ($row->last_name ?? ''));
        if ($middle !== '' && strcasecmp($middle, $first) === 0) {
            $row->middle_name = '';
        }
        if ($last !== '' && strcasecmp($last, $first) === 0) {
            $row->last_name = '';
        }
    }
}