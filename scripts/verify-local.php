<?php
// All destructive test setup is confined to newly created random databases.
use Symfony\Component\Process\Process;

$root=dirname(__DIR__);require $root.'/backend/vendor/autoload.php';
$socket=$root.'/.runtime/postgres-socket';$port='55432';$name='hides_verify_'.bin2hex(random_bytes(6));
try{$pdo=new PDO('pgsql:host='.$socket.';port='.$port.';dbname=postgres','hides_local_admin',null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);}catch(PDOException $e){fwrite(STDERR,"Cannot connect to the project's PostgreSQL cluster. Run this from a terminal with local database access. No database was changed.\n");exit(1);}
$pdo->exec('CREATE DATABASE "'.$name.'"');
$env=['APP_ENV'=>'testing','APP_KEY'=>'base64:'.base64_encode(random_bytes(32)),'DB_CONNECTION'=>'pgsql','DB_HOST'=>$socket,'DB_PORT'=>$port,'DB_DATABASE'=>$name,'DB_USERNAME'=>'hides_local_admin','DB_PASSWORD'=>'','DB_URL'=>'','SESSION_DRIVER'=>'database','CACHE_STORE'=>'array','MAIL_MAILER'=>'array','REQUIRE_PRIVILEGED_MFA'=>'false'];
$run=function(array $command,string $cwd)use($env){$p=new Process($command,$cwd,$env);$p->setTimeout(600);$p->mustRun(fn($type,$output)=>print($output));};
try{
    $run(['php','artisan','test'],$root.'/backend');
    $run(['npm','run','build'],$root.'/frontend');
    if(in_array('--browser',$argv,true)){
        $run(['php','artisan','migrate:fresh','--seed','--force'],$root.'/backend');
        $run(['php','tests/Support/browser-owner.php'],$root.'/backend');
        $run(['npm','run','test:e2e'],$root.'/frontend');
    }
    echo "Verification passed on isolated database $name.\n";
}finally{
    // Only the exact random database created above is removed, never the application database.
    $pdo->exec('DROP DATABASE "'.$name.'" WITH (FORCE)');
}
