<?php

namespace Tests\Feature;

use App\Utils\StringUtils;
use Tests\BaseTestCase;

class StringUtilsTest extends BaseTestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function 조사_표기를_앞_글자의_받침에_맞는_조사로_바꾼다()
    {
        // 받침 없음
        $this->assertSame('인증번호는 10자를 초과할 수 없습니다.', StringUtils::resolveJosa('인증번호(은)는 10자를 초과할 수 없습니다.'));
        $this->assertSame('선택한 부모 예시가 올바르지 않습니다.', StringUtils::resolveJosa('선택한 부모 예시(이)가 올바르지 않습니다.'));
        $this->assertSame('연락처를 입력해주세요.', StringUtils::resolveJosa('연락처(을)를 입력해주세요.'));
        // 받침 있음
        $this->assertSame('종료일은 시작일보다 이후거나 같아야 합니다.', StringUtils::resolveJosa('종료일(은)는 시작일보다 이후거나 같아야 합니다.'));
        $this->assertSame('선택한 유형이 올바르지 않습니다.', StringUtils::resolveJosa('선택한 유형(이)가 올바르지 않습니다.'));
        $this->assertSame('이메일을 입력해주세요.', StringUtils::resolveJosa('이메일(을)를 입력해주세요.'));
        // 한 문장에 표기가 여러 개 있으면 각각 앞 글자를 본다
        $this->assertSame('비밀번호와 닉네임은 서로 달라야 합니다.', StringUtils::resolveJosa('비밀번호(와)과 닉네임(은)는 서로 달라야 합니다.'));
        $this->assertSame('닉네임과 비밀번호가 일치해야 합니다.', StringUtils::resolveJosa('닉네임(와)과 비밀번호(이)가 일치해야 합니다.'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 숫자와_영문_뒤의_조사는_읽는_소리로_고른다()
    {
        // 10 은 '십', 5 는 '오'
        $this->assertSame('10을 넘을 수 없습니다.', StringUtils::resolveJosa('10(을)를 넘을 수 없습니다.'));
        $this->assertSame('5를 넘을 수 없습니다.', StringUtils::resolveJosa('5(을)를 넘을 수 없습니다.'));
        // URL 은 '엘', SNS 는 '에스' 로 끝난다
        $this->assertSame('URL은 유효한 URL이어야 합니다.', StringUtils::resolveJosa('URL(은)는 유효한 URL이어야 합니다.'));
        $this->assertSame('SNS가 올바르지 않습니다.', StringUtils::resolveJosa('SNS(이)가 올바르지 않습니다.'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 괄호로_덧붙인_말과_닫는_따옴표는_건너뛰고_그_앞_글자로_조사를_고른다()
    {
        // 괄호 안은 읽지 않으므로 괄호 앞의 '소' 에 맞춘다
        $this->assertSame('주소(상세주소 포함)를 입력해주세요.', StringUtils::resolveJosa('주소(상세주소 포함)(을)를 입력해주세요.'));
        $this->assertSame("'제목'은 문자열이어야 합니다.", StringUtils::resolveJosa("'제목'(은)는 문자열이어야 합니다."));
        $this->assertSame('[제목]은 문자열이어야 합니다.', StringUtils::resolveJosa('[제목](은)는 문자열이어야 합니다.'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 하이픈_제거는_문자열_0_을_빈_값으로_보지_않는다()
    {
        // 빈 값을 empty() 로 판정하던 때는 문자열 '0' 도 null 이 됐다
        $this->assertSame('0', StringUtils::removeHyphen('0'));
        $this->assertSame('01012345678', StringUtils::removeHyphen('010-1234-5678'));
        $this->assertSame('01012345678', StringUtils::removeHyphen('010 1234 5678'));
        $this->assertNull(StringUtils::removeHyphen(''));
        $this->assertNull(StringUtils::removeHyphen(null));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 숫자_추출은_문자열_0_을_빈_값으로_보지_않는다()
    {
        // empty() 로 판정하던 때는 '0' 이 null 이 되어 휴대폰 "0" 으로 가입, 로그인하면 isVerified(string) 에서 500 이 났다
        $this->assertSame('0', StringUtils::extractNumber('0'));
        $this->assertSame('01012345678', StringUtils::extractNumber('010-1234-5678'));
        $this->assertNull(StringUtils::extractNumber(''));
        $this->assertNull(StringUtils::extractNumber(null));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 연락처에_번호_종류에_맞는_자리로_하이픈을_넣는다()
    {
        $this->assertSame('010-1234-5678', StringUtils::addHyphen('01012345678'));
        $this->assertSame('02-123-4567', StringUtils::addHyphen('021234567'));
        $this->assertSame('02-1234-5678', StringUtils::addHyphen('0212345678'));
        $this->assertSame('031-123-4567', StringUtils::addHyphen('0311234567'));
        $this->assertSame('1588-1234', StringUtils::addHyphen('15881234'));
        // 1 로 시작해도 8자리가 아니면 대표번호가 아니다 (프론트와 같다)
        $this->assertSame('101-234-5678', StringUtils::addHyphen('1012345678'));
        // 나눌 자리를 알 수 없는 번호는 그대로다
        $this->assertSame('123456789', StringUtils::addHyphen('123456789'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 받침을_알_수_없는_글자_뒤의_표기와_표기가_없는_문장은_그대로_둔다()
    {
        $this->assertSame('(은)는 맨 앞에 있습니다.', StringUtils::resolveJosa('(은)는 맨 앞에 있습니다.'));
        $this->assertSame('값 (을)를 입력해주세요.', StringUtils::resolveJosa('값 (을)를 입력해주세요.'));
        $this->assertSame('제목을 입력해주세요.', StringUtils::resolveJosa('제목을 입력해주세요.'));
    }
}
