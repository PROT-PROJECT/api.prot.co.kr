<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /*
     * 테스트는 실제 S3 에 닿지 않는다. 미디어(media-library 기본 디스크가 s3)와 파일 저장을 모두 가짜 디스크로 받는다.
     * 2026-11-12 마리오부킹에서 확인: 테스트가 로컬 .env.testing 의 AWS 키로 로컬 개발용 버킷에 파일을 실제로 올리고 있었다
     * (업로드가 성공해서 테스트가 통과했다. 같은 키를 이 템플릿의 .env.testing 도 쓴다).
     * phpunit.xml 도 AWS 키와 버킷을 가짜 값으로 덮어써서, 이 가짜를 거치지 않는 호출이 생겨도 실제 버킷에 올라가지 않는다
     */
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('s3');

        /*
         * media-library 가 이미지를 줄일 때 쓰는 임시 폴더(기본 storage/media-library/temp)도 가짜 디스크가 있는 testing 폴더(gitignore) 아래에 둔다.
         * 기본 자리에 두면 테스트마다 빈 temp 폴더가 생기고, 테스트 프로세스가 중간에 멈추면 이미지 파일이 작업 트리에 남는다
         */
        config(['media-library.temporary_directory_path' => storage_path('framework/testing/media-library-temp')]);
    }
}
