<?php
use Symfony\Component\Process\Process;
$root=dirname(__DIR__);require $root.'/backend/vendor/autoload.php';
$dir=realpath($argv[1]??'');if(!$dir||!is_file($dir.'/manifest.json'))throw new RuntimeException('Pass a completed backup directory.');
$manifest=json_decode(file_get_contents($dir.'/manifest.json'),true,512,JSON_THROW_ON_ERROR);
foreach(['database.dump'=>'database_sha256','private-documents.zip'=>'documents_sha256'] as $file=>$key)if(!hash_equals($manifest[$key],hash_file('sha256',$dir.'/'.$file)))throw new RuntimeException('Backup checksum mismatch.');
$archive=new ZipArchive;if($archive->open($dir.'/private-documents.zip',ZipArchive::CHECKCONS)!==true)throw new RuntimeException('Private-document archive is invalid.');$archive->close();
$name='hides_restore_'.bin2hex(random_bytes(6));$socket=$root.'/.runtime/postgres-socket';
$pdo=new PDO('pgsql:host='.$socket.';port=55432;dbname=postgres','hides_local_admin',null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$pdo->exec('CREATE DATABASE "'.$name.'"');
try{
    $p=new Process(['pg_restore','--exit-on-error','--no-owner','--no-acl','--host='.$socket,'--port=55432','--username=hides_local_admin','--dbname='.$name,$dir.'/database.dump']);$p->setTimeout(600);$p->mustRun();
    $restored=new PDO('pgsql:host='.$socket.';port=55432;dbname='.$name,'hides_local_admin',null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $tables=$restored->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='public'")->fetchColumn();
    $unbalanced=$restored->query('SELECT COUNT(*) FROM (SELECT journal_entry_id FROM journal_entry_lines GROUP BY journal_entry_id HAVING SUM(debit) <> SUM(credit)) x')->fetchColumn();
    if($tables<10||$unbalanced)throw new RuntimeException('Restored database failed basic schema/accounting checks.');
    echo "Restore rehearsal passed: $tables tables; all journals balanced. Private archive checksum/structure verified.\n";
    $restored=null;
}finally{$pdo->exec('DROP DATABASE "'.$name.'" WITH (FORCE)');}
