<?php
use App\Models\{User,Setting};
use App\Services\AccessPolicy;
use Illuminate\Http\Request;
if (getenv('APP_ENV') !== 'testing' || getenv('DB_DATABASE') !== '/tmp/test.sqlite') exit(1);
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
function check($v,$msg){if(!$v)throw new Exception($msg);echo "OK $msg\n";}
Setting::create(['id'=>2,'value'=>['proofHash'=>hash('sha256','test'),'address'=>'192.168.20.68','host'=>'local.test','enforce'=>true]]);
check(AccessPolicy::active(),'policy');
foreach([['local.test','192.168.20.68',true],['local.test','192.168.20.67',false],['public.test','192.168.20.68',false],['local.test','',false]] as [$h,$ip,$yes]){
$r=Request::create('https://'.$h.'/workspace','GET',[],[],[],['HTTP_X_OLYMPRA_LOCAL'=>$ip,'HTTP_X_OLYMPRA_PROOF'=>'test']);
check(AccessPolicy::local($r)===$yes,"route $h $ip");
}
$u=User::create(['name'=>'Test','subject'=>'local:test','role'=>'admin','email'=>'dummy@example.org','local_login_enabled'=>true,'password'=>bin2hex(random_bytes(24))]);
$mw=new App\Http\Middleware\RequireFactor;
function testGate($path,$method,$status,$ip=''){
global $mw,$u;
$r=Request::create('https://local.test/'.$path,$method,[],[],[],['HTTP_X_OLYMPRA_LOCAL'=>$ip,'HTTP_X_OLYMPRA_PROOF'=>'test','HTTP_ACCEPT'=>'application/json']);
$r->setLaravelSession(session()->driver());
$r->session()->put('factor.user',$u->id);
$r->setUserResolver(fn()=>$u);
try{$result=$mw->handle($r,fn()=>response('ok'))->getStatusCode();}catch(Symfony\Component\HttpKernel\Exception\HttpException $e){$result=$e->getStatusCode();}
check($result===$status,"$path $result");
}
testGate('api/users','GET',403,'192.168.20.68');
testGate('api/me/mfa/setup','POST',200,'192.168.20.68');
testGate('auth/authentik/redirect','GET',403);
$u->subject='local:breakglass';
testGate('api/users','GET',200,'192.168.20.68');
testGate('api/users','GET',403);
