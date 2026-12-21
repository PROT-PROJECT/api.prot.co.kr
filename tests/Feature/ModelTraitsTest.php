<?php

namespace Tests\Feature;

use App\Models\Center;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Tests\BaseTestCase;
use Tests\Models\DescendingOrderedItem;
use Tests\Models\OrderedItem;

class ModelTraitsTest extends BaseTestCase
{
    protected function afterRefreshingDatabase()
    {
        OrderedItem::createTable();
    }

    protected function tearDown(): void
    {
        OrderedItem::clearRows();

        parent::tearDown();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 순서를_비우고_저장하면_최댓값_다음_번호를_받는다()
    {
        $this->assertEquals(1, OrderedItem::create()->order);

        OrderedItem::create(['order' => 5]);

        $this->assertEquals(6, OrderedItem::create()->order);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 방향을_정하지_않은_모델은_순서가_작은_것부터_정렬한다()
    {
        $second = OrderedItem::create(['order' => 2]);
        $first = OrderedItem::create(['order' => 1]);

        $this->assertEquals([$first->id, $second->id], OrderedItem::query()->ordered()->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 큰_값이_먼저인_모델은_새로_만든_것이_맨_위에_온다()
    {
        $first = DescendingOrderedItem::create();
        $second = DescendingOrderedItem::create();

        $this->assertEquals([$second->id, $first->id], DescendingOrderedItem::query()->ordered()->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_IP_가_같은_글을_다시_보면_그날은_세지_않고_다른_IP_는_센다()
    {
        $item = OrderedItem::create();

        $item->countView('10.0.0.1');
        $item->countView('10.0.0.1');
        $this->assertEquals(1, $item->fresh()->view_count);

        $item->countView('10.0.0.2');
        $this->assertEquals(2, $item->fresh()->view_count);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_IP_라도_다른_글은_따로_센다()
    {
        $first = OrderedItem::create();
        $second = OrderedItem::create();

        $first->countView('10.0.0.1');
        $second->countView('10.0.0.1');

        $this->assertEquals(1, $first->fresh()->view_count);
        $this->assertEquals(1, $second->fresh()->view_count);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 날짜가_바뀌면_같은_IP_도_다시_센다()
    {
        $item = OrderedItem::create();

        $this->travelTo(now()->setTime(23, 50));
        $item->countView('10.0.0.1');
        $this->travelTo(now()->addDay()->setTime(0, 10));
        $item->countView('10.0.0.1');

        $this->assertEquals(2, $item->fresh()->view_count);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 조회수를_올려도_수정일은_바뀌지_않는다()
    {
        $this->travelTo(now()->subDay());
        $item = OrderedItem::create();
        $updatedAt = $item->fresh()->updated_at;
        $this->travelBack();

        $item->countView('10.0.0.1');

        $item->refresh();
        $this->assertEquals(1, $item->view_count);
        $this->assertEquals($updatedAt, $item->updated_at);
    }

    private function makeBlobImage(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('blob', UploadedFile::fake()->image('edited.png')->get())->mimeType('image/png');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 남길_미디어는_파일_이름이_같아도_id_로_고른다()
    {
        $center = Center::factory()->create();
        $center->photoImgs()->syncMedia([$this->makeBlobImage(), $this->makeBlobImage()]);

        $photos = $center->photoImgs()->useMedia();
        $this->assertEquals(['blob.png', 'blob.png'], collect($photos)->pluck('name')->all());

        $center->photoImgs()->syncMedia([$photos[0]]);

        $this->assertEquals([$photos[0]['id']], collect($center->photoImgs()->useMedia())->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 사진은_남길_id_와_새_파일을_같이_보내면_보내지_않은_사진만_지운다()
    {
        $center = Center::factory()->create();
        $center->photoImgs()->syncMedia([UploadedFile::fake()->image('first.jpg'), UploadedFile::fake()->image('second.jpg')]);
        [$first] = $center->photoImgs()->useMedia();

        $center->photoImgs()->syncMedia([['id' => (string) $first['id']], UploadedFile::fake()->image('third.jpg')]);

        $this->assertEquals(['first.jpg', 'third.jpg'], collect($center->photoImgs()->useMedia())->pluck('name')->all());

        $center->photoImgs()->syncMedia(null);
        $this->assertEquals([], $center->photoImgs()->useMedia());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 하나만_두는_미디어는_id_로_남기고_새_파일로_바꾸고_비우면_지운다()
    {
        foreach ([[User::factory()->create(), 'img', 'img'], [Center::factory()->create(), 'logoImg', 'logo_img']] as [$model, $collection, $collectionName]) {
            $model->{$collection}()->syncMedia(UploadedFile::fake()->image('before.jpg'));
            $before = $model->{$collection}()->useMedia();

            $model->{$collection}()->syncMedia($before);
            $this->assertEquals($before['id'], $model->{$collection}()->useMedia()['id']);

            $model->{$collection}()->syncMedia(UploadedFile::fake()->image('after.jpg'));
            $this->assertEquals('after.jpg', $model->{$collection}()->useMedia()['name']);
            $this->assertCount(1, $model->fresh()->getMedia($collectionName));

            $model->{$collection}()->syncMedia(null);
            $this->assertNull($model->{$collection}()->useMedia());
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 미디어는_추측할_수_없는_저장_이름으로_두고_올린_이름을_보여_준다()
    {
        $center = Center::factory()->create();
        $center->photoImgs()->syncMedia([UploadedFile::fake()->image('IMG.cgi.jpg'), $this->makeBlobImage()]);

        $photos = $center->photoImgs()->useMedia();
        $this->assertEquals(['IMG.cgi.jpg', 'blob.png'], collect($photos)->pluck('name')->all());

        $medias = $center->fresh()->getMedia('photo_imgs')->values();
        foreach (['jpg', 'png'] as $index => $extension) {
            $fileName = $medias[$index]->file_name;
            $this->assertMatchesRegularExpression("/^[A-Za-z0-9]{40}\\.{$extension}$/", $fileName);
            $this->assertStringStartsWith(pathinfo($fileName, PATHINFO_FILENAME), basename(parse_url($photos[$index]['url'], PHP_URL_PATH)));
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다른_모델의_미디어_id_를_보내도_이_모델에_붙지_않는다()
    {
        $center = Center::factory()->create();
        $other = Center::factory()->create();
        $other->photoImgs()->syncMedia([UploadedFile::fake()->image('other.jpg')]);
        $otherPhoto = $other->photoImgs()->useMedia()[0];

        $center->photoImgs()->syncMedia([$otherPhoto]);

        $this->assertEquals([], $center->photoImgs()->useMedia());
        $this->assertEquals([$otherPhoto['id']], collect($other->photoImgs()->useMedia())->pluck('id')->all());
    }
}
