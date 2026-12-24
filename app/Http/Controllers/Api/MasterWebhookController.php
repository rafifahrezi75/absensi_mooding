<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessMoodingMasterWebhook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class MasterWebhookController extends Controller
{
    public function receive(Request $r)
    {
        $key=(string)config('mooding.integration_key');
        $secret=(string)config('mooding.integration_secret');
        $ts=(string)$r->header('X-Timestamp');
        abort_unless($key!==''&&strlen($secret)>=32&&ctype_digit($ts)&&abs(time()-(int)$ts)<=300&&hash_equals($key,(string)$r->header('X-Integration-Key')),401);
        $signature=hash_hmac('sha256',"POST\n/".ltrim($r->path(),'/')."\n".$ts."\n".$r->getContent(),$secret);
        abort_unless(hash_equals($signature,(string)$r->header('X-Signature')),403);
        $d=$r->validate(['event_id'=>'required|uuid','company_id'=>'required|integer|min:1','event_type'=>'required|string|max:80']);
        abort_unless(in_array((int)$d['company_id'],array_map('intval',config('mooding.company_ids',[])),true),403);
        DB::table('mooding_webhook_inbox')->insertOrIgnore(['id'=>$d['event_id'],'company_id'=>$d['company_id'],'event_type'=>$d['event_type'],'created_at'=>now(),'updated_at'=>now()]);
        $row=DB::table('mooding_webhook_inbox')->where('id',$d['event_id'])->first();
        abort_unless($row&&(int)$row->company_id===(int)$d['company_id']&&$row->event_type===$d['event_type'],409);
        if(!$row->processed_at)ProcessMoodingMasterWebhook::dispatch()->onConnection('database')->onQueue('attendance-master');
        return response()->json(['accepted'=>true,'processed'=>(bool)$row->processed_at],202);
    }
}
