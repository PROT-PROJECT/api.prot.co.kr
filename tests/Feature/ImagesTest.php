<?php

namespace Tests\Feature;

use App\Models\Image;
use App\Providers\RouteServiceProvider;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\BaseTestCase;

class ImagesTest extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('s3');

        $this->logout();
    }

    private function upload(UploadedFile $file)
    {
        return $this->json('post', '/api/images', ['file' => $file]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이미지를_올리면_주소를_돌려준다()
    {
        $response = $this->upload(UploadedFile::fake()->image('photo.jpg'))->assertStatus(200);

        $media = Image::query()->sole()->getFirstMedia('file');
        $this->assertEquals('photo.jpg', $media->name);
        $this->assertStringEndsWith('/' . $media->file_name, $response->json());
        $this->assertStringNotContainsString('photo', $response->json());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이름_가운데에_막힌_확장자_조각이_있는_이미지도_올리고_추측할_수_없는_이름으로_둔다()
    {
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

        $this->upload(UploadedFile::fake()->create('icon.svg', 10, 'image/svg+xml'))->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이름과_내용의_형식이_다른_파일은_올릴_수_없다()
    {
        $this->upload(UploadedFile::fake()->create('fake.jpg', 10, 'text/html'))->assertStatus(422);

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
}
