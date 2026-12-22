<?php

namespace App\Utils;

// 검증 룰(*_RULE)과 정규식 패턴 모음. 프론트 lib/util/regex.js 와 같은 규칙을 유지한다
final class Regex
{
    const USERNAME_RULE = 'regex:/^(?=.*[a-z])(?=.*\d)[a-z\d]{8,16}$/';
    const PASSWORD_RULE = 'regex:/^(?:(?=.*[a-z])(?=.*[A-Z])(?=.*\d)|(?=.*[a-z])(?=.*[A-Z])(?=.*[\W_])|(?=.*[a-z])(?=.*\d)(?=.*[\W_])|(?=.*[A-Z])(?=.*\d)(?=.*[\W_])).{8,16}$/';
    const URL_RULE = 'regex:/^https?:\/\//';
    // 연락처: 숫자와 하이픈만 허용 (하이픈은 저장 전에 제거한다)
    const CONTACT_RULE = 'regex:/^[\d-]+$/';
    // 휴대폰: 숫자 10 ~ 11자리. 숫자 사이에 하이픈이 섞여도 된다 (휴대폰 인증, 가입, 로그인. 일반 전화는 CONTACT_RULE)
    const MOBILE_RULE = 'regex:/^(\d-?){9,10}\d$/';
    // 일반 전화: 숫자 8 ~ 11자리 (1588-1234 같은 대표번호부터 휴대폰까지). 숫자 사이에 하이픈이 섞여도 된다 (센터 대표 전화. 저장 전에 숫자만 남긴다)
    const PHONE_RULE = 'regex:/^(\d-?){7,10}\d$/';
    // 요일별 시간의 시작 HH:MM (00:00 ~ 23:59). 규칙에는 'regex:' . Regex::HOUR_MINUTE 로 쓴다
    const HOUR_MINUTE = '/^([01]\d|2[0-3]):[0-5]\d$/';
    // 요일별 시간의 끝 HH:MM (00:01 ~ 24:00). 24시까지 여는 날을 받는다
    const HOUR_MINUTE_END = '/^(?!00:00$)(([01]\d|2[0-3]):[0-5]\d|24:00)$/';
    // 정각 HH:00 (00:00 ~ 23:00). 상담 신청 시간 칸은 정각에 시작하는 1시간이다
    const ON_THE_HOUR = '/^([01]\d|2[0-3]):00$/';
}
