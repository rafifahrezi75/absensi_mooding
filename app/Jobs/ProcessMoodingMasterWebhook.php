<?php
namespace App\Jobs;
use App\Services\MoodingIntegrationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
class ProcessMoodingMasterWebhook implements ShouldQueue
{
    use Dispatchable,InteractsWithQueue,Queueable;
    public $tries=8;
    public $timeout=240;
    public function backoff(): array {return [5,15,30,60,120,300,600];}
    public function handle(MoodingIntegrationService $integration): void
    {
        $lock=Cache::lock('mooding-webhook-worker',300);
        if(!$lock->get()){$this->release(10);return;}
        try{
            $ids=DB::table('mooding_webhook_inbox')->whereNull('processed_at')->pluck('id');
            if($ids->isEmpty())return;
            $result=$integration->syncMaster();
            if($result['failed']>0)throw new \RuntimeException('Master sync belum lengkap');
            DB::table('mooding_webhook_inbox')->whereIn('id',$ids)->update(['processed_at'=>now(),'updated_at'=>now()]);
        }finally{$lock->release();}
    }
}
