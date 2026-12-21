<?php

namespace App\Utils;

use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Support\Facades\Log;

class Mail
{
    private $builder;

    private $to;
    private $cc;
    private $bcc;

    private function __construct($builder, $to)
    {
        $this->builder = $builder;
        $this->to = $to;
    }

    private static function resolveEmail($email)
    {
        return Environment::isLocal() ? config('app.test_email') : $email;
    }

    public static function to(string | array $email): self
    {
        $to = self::resolveEmail($email);
        return new self(\Illuminate\Support\Facades\Mail::to($to), $to);
    }

    public function bcc(string | array $email): Mail
    {
        $this->bcc = self::resolveEmail($email);
        $this->builder->bcc($this->bcc);
        return $this;
    }

    public function cc(string | array $email): Mail
    {
        $this->cc = self::resolveEmail($email);
        $this->builder->cc($this->cc);
        return $this;
    }

    public function send(Mailable $mailable): Result
    {
        try {
            $this->builder->send($mailable);
            return Result::success();
        } catch (\Exception $e) {
            Log::error('메일 전송 실패', [
                'mail' => class_basename($mailable),
                'to' => $this->to,
                'cc' => $this->cc,
                'bcc' => $this->bcc,
                'exception' => $e->getMessage(),
            ]);
            return Result::failed($e->getMessage());
        }
    }
}
