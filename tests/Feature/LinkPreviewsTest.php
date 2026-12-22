<?php

namespace Tests\Feature;

use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Services\HostResolver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesLessons;

/*
 * 수업일지 추가 PT 일지 링크 시트의 링크 미리보기 (GET /api/trainer/link-previews, LinkPreview).
 * DNS 는 묻지 않고 호스트마다 정한 IP 를 돌려주는 HostResolver 로 바꿔 끼운다. 외부 요청은 Http::fake 로 받는다
 */
class LinkPreviewsTest extends BaseTestCase
{
    use CreatesLessons;

    // 호스트 => IP 목록. 없는 호스트는 찾지 못한 것(빈 배열)이다
    private array $hostIps = [
        'www.youtube.com' => ['142.250.196.110'],
        'www.amc.seoul.kr' => ['211.115.66.3'],
        'blog.example.co.kr' => ['93.184.216.34'],
        'intranet.example.com' => ['10.0.0.5'],
        'mixed.example.com' => ['93.184.216.34', '127.0.0.1'],
        // IPv4 를 품은 IPv6 AAAA 레코드 (127.0.0.1)
        'mapped.example.com' => ['::ffff:7f00:1'],
        'nat64.example.com' => ['64:ff9b::7f00:1'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLessonPeople();
        $this->app->instance(HostResolver::class, new class($this->hostIps) extends HostResolver {
            public function __construct(private array $hostIps)
            {
            }

            // 실제 HostResolver 처럼 IP 로 적은 호스트는 그 IP 다
            public function resolve(string $host): array
            {
                return filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $this->hostIps[$host] ?? [];
            }
        });
        Http::preventStrayRequests();
    }

    private function getPreview(?string $url)
    {
        return $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/link-previews', ['url' => $url]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_YouTube_영상의_제목_채널_썸네일을_미리볼_수_있다()
    {
        $url = 'https://www.youtube.com/watch?v=office-stretching';
        Http::fake([
            'www.youtube.com/oembed*' => Http::response([
                'title' => '사무실에서 하는 허리 스트레칭',
                'author_name' => '서울아산병원',
                'thumbnail_url' => 'https://i.ytimg.com/vi/office-stretching/hqdefault.jpg',
            ]),
        ]);

        $this->getPreview($url)
            ->assertStatus(200)
            ->assertJsonPath('data', [
                'url' => $url,
                'domain' => 'youtube.com',
                'title' => '사무실에서 하는 허리 스트레칭',
                'site_name' => '서울아산병원',
                'image_url' => 'https://i.ytimg.com/vi/office-stretching/hqdefault.jpg',
                'is_youtube' => 1,
            ]);

        Http::assertSent(fn (Request $request) => $request['url'] === $url && $request['format'] === 'json');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_웹페이지의_og_태그로_미리볼_수_있다()
    {
        $html = '<html><head><meta property="og:title" content="  허리 통증 줄이는 생활 습관 "><meta property="og:site_name" content="서울아산병원">'
            . '<meta property="og:image" content="/images/back-pain.jpg"><title>무시되는 제목</title></head><body></body></html>';
        Http::fake(['www.amc.seoul.kr/*' => Http::response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8'])]);

        $this->getPreview('https://www.amc.seoul.kr/health/back-pain')
            ->assertStatus(200)
            ->assertJsonPath('data.title', '허리 통증 줄이는 생활 습관')
            ->assertJsonPath('data.site_name', '서울아산병원')
            ->assertJsonPath('data.domain', 'amc.seoul.kr')
            ->assertJsonPath('data.image_url', 'https://www.amc.seoul.kr/images/back-pain.jpg')
            ->assertJsonPath('data.is_youtube', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function og_태그가_없으면_title_을_쓰고_EUC_KR_페이지도_읽는다()
    {
        $html = mb_convert_encoding('<html><head><meta charset="euc-kr"><title>스쿼트 자세 바로잡기</title></head></html>', 'EUC-KR', 'UTF-8');
        Http::fake(['blog.example.co.kr/*' => Http::response($html, 200, ['Content-Type' => 'text/html'])]);

        $this->getPreview('https://blog.example.co.kr/squat')
            ->assertStatus(200)
            ->assertJsonPath('data.title', '스쿼트 자세 바로잡기')
            ->assertJsonPath('data.site_name', null)
            ->assertJsonPath('data.image_url', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 리다이렉트를_따라가_마지막_페이지를_읽는다()
    {
        Http::fake([
            'blog.example.co.kr/short' => Http::response('', 301, ['Location' => '/posts/squat']),
            'blog.example.co.kr/posts/squat' => Http::response('<head><meta property="og:title" content="스쿼트 자세 바로잡기"><meta property="og:image" content="cover.jpg"></head>', 200, ['Content-Type' => 'text/html']),
        ]);

        $this->getPreview('https://blog.example.co.kr/short')
            ->assertStatus(200)
            ->assertJsonPath('data.title', '스쿼트 자세 바로잡기')
            ->assertJsonPath('data.image_url', 'https://blog.example.co.kr/posts/cover.jpg');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 내부망_주소는_읽지_않고_도메인만_돌려준다()
    {
        // 요청이 나가면 제목이 붙는 응답을 주고, 아무 요청도 나가지 않았는지 본다
        Http::fake(['*' => Http::response('<title>내부 페이지</title>', 200, ['Content-Type' => 'text/html'])]);
        $urls = [
            'http://intranet.example.com/admin',
            // IP 하나라도 내부 주소면 열지 않는다
            'https://mixed.example.com/page',
            'http://127.0.0.1/server-status',
            'http://0.0.0.0/server-status',
            'http://[::1]/server-status',
            'http://169.254.169.254/latest/meta-data',
            'http://100.64.0.1/admin',
            // IPv4 를 품은 IPv6 는 그 IPv4 로 연결될 수 있다
            'http://[::ffff:127.0.0.1]/server-status',
            'http://mapped.example.com/admin',
            'http://nat64.example.com/admin',
            // 기본 포트가 아니면 열지 않는다
            'https://blog.example.co.kr:8443/squat',
            // 찾지 못한 호스트
            'https://unknown.example.com/page',
        ];

        foreach ($urls as $url) {
            $this->getPreview($url)->assertStatus(200)->assertJsonPath('data.title', null)->assertJsonPath('data.image_url', null);
        }

        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 공개_주소에서_내부_주소로_리다이렉트하면_따라가지_않는다()
    {
        Http::fake([
            'blog.example.co.kr/*' => Http::response('', 302, ['Location' => 'http://intranet.example.com/admin']),
            'intranet.example.com/*' => Http::response('<title>내부 페이지</title>', 200, ['Content-Type' => 'text/html']),
        ]);

        $this->getPreview('https://blog.example.co.kr/redirect-to-intranet')->assertStatus(200)->assertJsonPath('data.title', null);

        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $request) => parse_url($request->url(), PHP_URL_HOST) === 'intranet.example.com');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function HTML_이_아니거나_응답이_실패하면_빈_미리보기다()
    {
        Http::fake([
            'blog.example.co.kr/video.mp4' => Http::response('binary', 200, ['Content-Type' => 'video/mp4']),
            'blog.example.co.kr/missing' => Http::response('<title>찾을 수 없음</title>', 404, ['Content-Type' => 'text/html']),
            'www.youtube.com/oembed*' => Http::response('Not Found', 404),
        ]);

        foreach (['https://blog.example.co.kr/video.mp4', 'https://blog.example.co.kr/missing', 'https://www.youtube.com/watch?v=private-video'] as $url) {
            $this->getPreview($url)->assertStatus(200)->assertJsonPath('data.title', null)->assertJsonPath('data.site_name', null)->assertJsonPath('data.image_url', null);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_주소는_하루_동안_다시_읽지_않고_빈_미리보기는_10분_뒤_다시_읽는다()
    {
        Http::fake([
            'blog.example.co.kr/squat' => Http::response('<title>스쿼트 자세 바로잡기</title>', 200, ['Content-Type' => 'text/html']),
            'blog.example.co.kr/busy' => Http::response('잠시 후 다시 시도해주세요', 503),
        ]);

        $this->getPreview('https://blog.example.co.kr/squat')->assertJsonPath('data.title', '스쿼트 자세 바로잡기');
        $this->getPreview('https://blog.example.co.kr/busy')->assertJsonPath('data.title', null);
        $this->travel(11)->minutes();
        $this->getPreview('https://blog.example.co.kr/squat')->assertJsonPath('data.title', '스쿼트 자세 바로잡기');
        $this->getPreview('https://blog.example.co.kr/busy')->assertJsonPath('data.title', null);

        // 제목을 읽은 주소는 한 번, 빈 미리보기 주소는 10분이 지나 두 번 읽었다
        Http::assertSentCount(3);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_내_수업일지에_붙은_링크를_미리볼_수_있다()
    {
        $this->fakeFcm();
        $linkUrl = 'https://www.youtube.com/watch?v=office-stretching';
        $lesson = $this->createEndedLesson();
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/lessons/{$lesson->id}/journal", ['review' => '오늘 수고하셨어요.', 'link_url' => $linkUrl])->assertStatus(200);
        Http::fake(['www.youtube.com/oembed*' => Http::response(['title' => '사무실에서 하는 허리 스트레칭', 'author_name' => '서울아산병원', 'thumbnail_url' => 'https://i.ytimg.com/vi/office-stretching/hqdefault.jpg'])]);

        $this->actingAs($this->user)->json('get', "/api/lessons/{$lesson->id}/link-preview")
            ->assertStatus(200)
            ->assertJsonPath('data.url', $linkUrl)
            ->assertJsonPath('data.title', '사무실에서 하는 허리 스트레칭')
            ->assertJsonPath('data.site_name', '서울아산병원');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_볼_수_없는_수업일지나_링크가_없는_수업일지의_링크를_미리볼_수_없다()
    {
        $this->fakeFcm();
        $lesson = $this->createEndedLesson();
        $getMemberPreview = fn ($user = null) => $this->actingAs($user ?? $this->user)->json('get', "/api/lessons/{$lesson->id}/link-preview");

        // 저장만 하고 보내기 전 (지난 수업 기록)
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/lessons/{$lesson->id}/journal", ['review' => '오늘 수고하셨어요.', 'link_url' => 'https://blog.example.co.kr/squat', 'send' => 0])->assertStatus(200);
        $getMemberPreview()->assertStatus(403)->assertJsonPath('message', LessonJournal::NOT_WRITTEN_MESSAGE);

        // 다른 회원의 수업
        $this->actingAs($this->kimMinsu)->json('post', "/api/trainer/lessons/{$lesson->id}/journal/send")->assertStatus(200);
        $getMemberPreview($this->other)->assertStatus(403)->assertJsonPath('message', Lesson::NOT_MY_LESSON_MESSAGE);

        // 링크를 뗀 수업일지
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/lessons/{$lesson->id}/journal", ['review' => '오늘 수고하셨어요.', 'link_url' => ''])->assertStatus(200);
        $getMemberPreview()->assertStatus(403)->assertJsonPath('message', LessonJournal::NO_LINK_MESSAGE);

        Http::assertNotSent(fn (Request $request) => parse_url($request->url(), PHP_URL_HOST) === 'blog.example.co.kr');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_자기_센터_수업일지에_붙은_링크를_미리볼_수_있다()
    {
        $this->fakeFcm();
        $linkUrl = 'https://www.youtube.com/watch?v=office-stretching';
        $lesson = $this->createEndedLesson();
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/lessons/{$lesson->id}/journal", ['review' => '오늘 수고하셨어요.', 'link_url' => $linkUrl])->assertStatus(200);
        Http::fake(['www.youtube.com/oembed*' => Http::response(['title' => '사무실에서 하는 허리 스트레칭', 'author_name' => '서울아산병원', 'thumbnail_url' => 'https://i.ytimg.com/vi/office-stretching/hqdefault.jpg'])]);

        $this->actingAs($this->gangnam->owner)->json('get', "/api/owner/lessons/{$lesson->id}/link-preview")
            ->assertStatus(200)
            ->assertJsonPath('data.url', $linkUrl)
            ->assertJsonPath('data.title', '사무실에서 하는 허리 스트레칭');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_보내지_않았거나_다른_센터_수업일지의_링크를_미리볼_수_없다()
    {
        $this->fakeFcm();
        $lesson = $this->createEndedLesson();
        $getOwnerPreview = fn ($owner = null) => $this->actingAs($owner ?? $this->gangnam->owner)->json('get', "/api/owner/lessons/{$lesson->id}/link-preview");

        // 저장만 하고 보내기 전 (지난 수업 기록)
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/lessons/{$lesson->id}/journal", ['review' => '오늘 수고하셨어요.', 'link_url' => 'https://blog.example.co.kr/squat', 'send' => 0])->assertStatus(200);
        $getOwnerPreview()->assertStatus(403)->assertJsonPath('message', LessonJournal::NOT_WRITTEN_MESSAGE);

        // 다른 센터 대표 (짐무드 선릉점이 지금 센터)
        $this->actingAs($this->kimMinsu)->json('post', "/api/trainer/lessons/{$lesson->id}/journal/send")->assertStatus(200);
        $seolleungOwner = $this->seolleung->owner;
        $seolleungOwner->update(['center_id' => $this->seolleung->id]);
        $getOwnerPreview($seolleungOwner)->assertStatus(403)->assertJsonPath('message', '자기 센터 수업만 볼 수 있습니다.');

        // 링크를 뗀 수업일지
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/lessons/{$lesson->id}/journal", ['review' => '오늘 수고하셨어요.', 'link_url' => ''])->assertStatus(200);
        $getOwnerPreview()->assertStatus(403)->assertJsonPath('message', LessonJournal::NO_LINK_MESSAGE);

        Http::assertNotSent(fn (Request $request) => parse_url($request->url(), PHP_URL_HOST) === 'blog.example.co.kr');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_http_https_주소만_미리볼_수_있다()
    {
        Http::fake();

        // 로그인하지 않으면 쓸 수 없다 (actingAs 뒤에는 로그인이 남아 먼저 본다)
        $this->json('get', '/api/trainer/link-previews', ['url' => 'https://blog.example.co.kr/squat'])->assertStatus(401);

        foreach ([null, 'javascript:alert(1)', 'ftp://files.example.com/a.mp4', 'blog.example.co.kr/squat'] as $url) {
            $this->getPreview($url)->assertStatus(422)->assertJsonValidationErrors('url');
        }

        Http::assertNothingSent();
    }
}
