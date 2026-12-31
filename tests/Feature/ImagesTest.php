<?php

namespace Tests\Feature;

use App\Models\Image;
use App\Models\Owner;
use App\Models\Trainer;
use App\Providers\RouteServiceProvider;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tymon\JWTAuth\Facades\JWTAuth;
use App\Utils\Constants;
use Tests\BaseTestCase;

class ImagesTest extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('s3');

        $this->actingAs(Owner::factory()->create());
    }

    private function upload(UploadedFile $file)
    {
        return $this->json('post', '/api/images', ['file' => $file]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이미지를_올리면_주소를_돌려준다()
    {
        $response = $this->upload(UploadedFile::fake()->image('photo.jpg'))->assertStatus(200);

        // 주소의 파일 이름은 올린 이름이 아니라 추측할 수 없는 저장 이름이다 (UseMedia::addMediaFile)
        $media = Image::query()->sole()->getFirstMedia('file');
        $this->assertEquals('photo.jpg', $media->name);
        $this->assertStringEndsWith('/' . $media->file_name, $response->json());
        $this->assertStringNotContainsString('photo', $response->json());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표와_관리자만_올릴_수_있다()
    {
        $this->actingAs($this->admin);
        $this->upload(UploadedFile::fake()->image('photo.jpg'))->assertStatus(200);

        foreach ([$this->user, Trainer::factory()->create()] as $account) {
            $this->actingAs($account);
            $this->upload(UploadedFile::fake()->image('photo.jpg'))->assertStatus(403);
        }

        $this->logout();
        $this->upload(UploadedFile::fake()->image('photo.jpg'))
            ->assertStatus(403)
            ->assertJsonPath('message', '로그인한 뒤 이미지를 올릴 수 있습니다.');

        $this->assertEquals(1, Image::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 화면처럼_토큰_헤더만_보내도_대표와_관리자를_알아본다()
    {
        foreach ([Owner::factory()->create(), $this->admin] as $account) {
            $token = JWTAuth::fromUser($account);
            $this->forgetLogin();

            $this->json('post', '/api/images', ['file' => UploadedFile::fake()->image('photo.jpg')], ['Authorization' => "Bearer {$token}"])
                ->assertStatus(200);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이름_가운데에_막힌_확장자_조각이_있는_이미지도_올리고_추측할_수_없는_이름으로_둔다()
    {
        /*
         * 미디어 디스크가 공개이고 주소가 {media id}/{저장 이름} 이라 저장 이름을 알 수 있으면 id 를 늘려 가며 남의 파일을 받을 수 있다.
         * 또 Spatie 는 저장 이름의 첫 점 뒤 모든 조각을 막는 확장자(pl, cgi 등)와 견줘 예외를 던져서, 마지막 확장자 검사를 통과한 IMG.cgi.jpg 가 500 이었다
         */
        $url = $this->upload(UploadedFile::fake()->image('IMG.cgi.jpg'))->assertStatus(200)->json();

        $media = Image::query()->sole()->getFirstMedia('file');
        $this->assertEquals('IMG.cgi.jpg', $media->name);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}\.jpg$/', $media->file_name);
        $this->assertStringEndsWith('/' . $media->file_name, $url);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 마지막_확장자가_막힌_확장자인_이미지는_올릴_수_없다()
    {
        $imageContent = UploadedFile::fake()->image('photo.jpg')->get();

        foreach (['photo.pl', 'photo.cgi', 'photo.jpg.php5', '.htaccess'] as $name) {
            $this->upload(UploadedFile::fake()->createWithContent($name, $imageContent))->assertStatus(422)->assertJsonValidationErrors('file');
        }

        $this->assertEquals(0, Image::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이미지가_아닌_파일은_올릴_수_없다()
    {
        $this->upload(UploadedFile::fake()->create('page.html', 10, 'text/html'))->assertStatus(422);
        $this->upload(UploadedFile::fake()->create('shell.php', 10, 'application/x-php'))->assertStatus(422);

        // svg 는 스크립트를 담을 수 있어 받지 않는다
        $this->upload(UploadedFile::fake()->create('icon.svg', 10, 'image/svg+xml'))->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이름과_내용의_형식이_다른_파일은_올릴_수_없다()
    {
        // 이름만 이미지인 파일
        $this->upload(UploadedFile::fake()->create('fake.jpg', 10, 'text/html'))->assertStatus(422);

        // 내용만 이미지인 파일 (이름이 .html 이면 받는 쪽에서 문서로 열릴 수 있다)
        $this->upload(UploadedFile::fake()->create('photo.html', 10, 'image/jpeg'))->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 크기_제한을_넘는_파일은_올릴_수_없다()
    {
        $this->upload(UploadedFile::fake()->image('big.jpg')->size(Image::MAX_UPLOAD_KILOBYTES + 1))->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_IP는_1분에_정해진_횟수까지만_올릴_수_있다()
    {
        for ($i = 0; $i < RouteServiceProvider::UPLOAD_REQUESTS_PER_MINUTE; $i++) {
            $this->upload(UploadedFile::fake()->image("photo{$i}.jpg"))->assertStatus(200);
        }

        $this->upload(UploadedFile::fake()->image('one-more.jpg'))->assertStatus(403);
    }


    #[\PHPUnit\Framework\Attributes\Test]
    public function 비밀번호를_바꾸기_전에_받은_토큰으로는_올릴_수_없다()
    {
        $upload = fn (string $token) => $this->forgetLogin()->json('post', '/api/images', ['file' => UploadedFile::fake()->image('photo.jpg')], ['Authorization' => "Bearer {$token}"]);

        foreach ([Owner::factory()->create(), $this->admin] as $account) {
            $oldToken = JWTAuth::fromUser($account);
            $this->travel(1)->minutes();
            $account->forceFill(['password_changed_at' => now()->format('Y-m-d H:i:s')])->save();

            $upload($oldToken)->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
            $upload(JWTAuth::fromUser($account))->assertStatus(200);
        }

        $this->assertEquals(2, Image::query()->count());
    }
}
