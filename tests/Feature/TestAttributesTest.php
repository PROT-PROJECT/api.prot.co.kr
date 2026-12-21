<?php

namespace Tests\Feature;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;

class TestAttributesTest extends TestCase
{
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
