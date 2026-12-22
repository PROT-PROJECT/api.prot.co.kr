<?php

namespace Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;

/*
 * PHPUnit 12 는 doc-comment 에 쓴 표시(test, dataProvider, depends, before 등)를 읽지 않는다.
 * test 로 표시한 메서드는 에러 없이 테스트에서 빠지고 나머지 표시도 에러 없이 무시되므로, tests 에 그런 표시가 남아있으면 실패하게 한다
 */
class TestAttributesTest extends TestCase
{
    // PHPUnit 10 이 읽던 doc-comment 표시. PHPUnit\Framework\Attributes 의 속성(Test, DataProvider, Depends 등)으로 바꿔 단다
    const DOC_COMMENT_ANNOTATIONS = [
        'test', 'testWith', 'testdox', 'dataProvider', 'depends', 'requires',
        'before', 'after', 'beforeClass', 'afterClass', 'preCondition', 'postCondition',
        'group', 'ticket', 'small', 'medium', 'large',
        'covers', 'coversDefaultClass', 'coversNothing', 'uses', 'usesDefaultClass',
        'doesNotPerformAssertions', 'runInSeparateProcess', 'runTestsInSeparateProcesses', 'runClassInSeparateProcess',
        'preserveGlobalState', 'backupGlobals', 'backupStaticAttributes', 'backupStaticProperties',
        'excludeGlobalVariableFromBackup', 'excludeStaticPropertyFromBackup',
    ];

    #[\PHPUnit\Framework\Attributes\Test]
    public function 테스트_표시는_doc_comment_대신_속성으로_단다()
    {
        $pattern = '/^\s*(\/\*\*|\*)\s*@(' . implode('|', self::DOC_COMMENT_ANNOTATIONS) . ')\b/m';
        $filesWithDocComment = collect((new Filesystem)->allFiles(dirname(__DIR__)))
            ->filter(fn ($file) => $file->getExtension() === 'php')
            ->filter(fn ($file) => preg_match($pattern, $file->getContents()))
            ->map(fn ($file) => $file->getRelativePathname())
            ->values()
            ->all();

        $this->assertSame([], $filesWithDocComment, 'PHPUnit\Framework\Attributes 의 속성(#[\PHPUnit\Framework\Attributes\Test], #[\PHPUnit\Framework\Attributes\DataProvider] 등)으로 바꿔주세요');
    }
}
