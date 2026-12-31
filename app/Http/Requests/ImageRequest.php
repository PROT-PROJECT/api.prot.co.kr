<?php

namespace App\Http\Requests;

use App\Models\Admin;
use App\Models\Image;
use App\Models\Owner;
use App\Utils\AuthUtils;
use App\Utils\Constants;
use Illuminate\Auth\Access\Response;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Arr;

class ImageRequest extends BaseFormRequest
{
    // 에디터를 쓰는 대표 웹과 관리자 웹만 올린다
    public function authorize(): Response
    {
        $account = AuthUtils::getAccount();

        if (!$account instanceof Owner && !$account instanceof Admin) {
            return Response::deny('로그인한 뒤 이미지를 올릴 수 있습니다.');
        }

        // 비밀번호를 바꾸기 전에 발급한 토큰은 대표, 관리자 API 와 같이 401 이다 (토큰 없는 actingAs 는 볼 발급 시각이 없다)
        $guard = auth(AuthUtils::getGuard($account));

        if ($guard->getToken() && $account->isTokenIssuedBeforePasswordChange((int) $guard->getPayload()->get('iat'))) {
            throw new HttpResponseException(response()->json(['message' => Constants::UNAUTHORIZED_MESSAGE, 'status_code' => 401], 401));
        }

        return Response::allow();
    }

    public function store()
    {
        $extensions = Arr::join(Image::UPLOAD_EXTENSIONS, ',');

        return [
            // mimes 는 파일 내용을, extensions 는 파일 이름을 본다. 내용만 이미지이고 이름이 .html 인 파일까지 막으려면 둘 다 필요하다
            // Spatie 가 저장을 막는 확장자(php, pl, cgi 등)는 다른 미디어 업로드와 같이 따로 막는다
            'file' => [
                'required',
                'file',
                "mimes:{$extensions}",
                "extensions:{$extensions}",
                'max:' . Image::MAX_UPLOAD_KILOBYTES,
                static::blockedExtensionRule([], '올릴 수 없는 파일 형식입니다.'),
            ],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
