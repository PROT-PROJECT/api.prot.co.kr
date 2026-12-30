<?php

namespace App\Exceptions;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * A list of the exception types that are not reported.
     *
     * @var array
     */
    protected $dontReport = [
        //
    ];

    /**
     * A list of the inputs that are never flashed for validation exceptions.
     *
     * @var array
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     *
     * @return void
     */
    public function register()
    {
        $this->reportable(function (Throwable $e) {
            //
        });

        $this->renderable(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*') && $e->getPrevious() instanceof ModelNotFoundException) {
                return response()->json(['message' => '요청한 정보를 찾을 수 없습니다.'], 404);
            }
        });

        // Cache::lock()->block() 을 기다리다 끝난 요청. 화면이 안내 문구를 띄우도록 요청 한도와 같이 403 으로 답한다
        $this->renderable(function (LockTimeoutException $e) {
            return response()->json(['message' => '요청이 많습니다. 잠시 후 다시 시도해주세요.', 'status_code' => 403], 403);
        });
    }
}
