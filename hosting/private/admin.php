<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once __DIR__.'/telegram.php';

switch($argv[1]??'check') {
    case 'check':
        foreach(['curl','pdo_sqlite','zip','openssl'] as $e) printf("%s: %s\n",$e, extension_loaded($e)?'OK':'MISSING');
        echo 'PHP '.PHP_VERSION."\n";
        echo is_file(__DIR__.'/config.php') ? "Config: mavjud\n" : "Config: kutilmoqda\n";
        break;
    case 'telegram-webhook':
        $cfg=config();
        $base=$cfg['origin']??''; $secret=$cfg['telegram_webhook_secret']??'';
        need((bool)preg_match('~^https://[A-Za-z0-9.-]+(?::[0-9]+)?(?:/[A-Za-z0-9._-]+)*$~D',$base)&&strlen($secret)>=32,'HTTPS origin va webhook secret kerak.');
        tg($cfg,'setWebhook',['url'=>$base.'/index.php?r=telegram','secret_token'=>$secret,'allowed_updates'=>['message']]);
        echo "Telegram webhook ro‘yxatga olindi.\n";
        break;
    case 'secret':
        echo bin2hex(random_bytes(32))."\n"; break;
    case 'password-hash':
        if (function_exists('stream_isatty') && stream_isatty(STDIN)) { fwrite(STDERR,"Parolni stdin orqali yuboring.\n"); exit(1); }
        $secret=rtrim((string)fgets(STDIN),"\r\n"); need(strlen($secret)>=20&&strlen($secret)<=70,'Parol 20–70 bayt bo‘lsin.');
        echo password_hash($secret,PASSWORD_DEFAULT)."\n"; break;
    default:
        fwrite(STDERR,"check | telegram-webhook | secret | password-hash\n"); exit(1);
}

