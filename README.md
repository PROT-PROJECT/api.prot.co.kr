# PROT API (api.prot.co.kr)

> 헬스장 회원앱, 트레이너앱, 대표·관리자 웹의 서버

![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?style=flat-square&logo=laravel&logoColor=white)
![PHP](https://img.shields.io/badge/PHP-8.5-777BB4?style=flat-square&logo=php&logoColor=white)
![MySQL](https://img.shields.io/badge/MySQL-8-4479A1?style=flat-square&logo=mysql&logoColor=white)
![Reverb](https://img.shields.io/badge/Reverb-WebSocket-FF2D20?style=flat-square)

센터(헬스장) 운영, PT 예약·수강권, 체크인, 레슨 일지, 쿠폰·포인트, 구독 결제, 채팅, 푸시 알림을 제공하는 Laravel 서버입니다. 화면은 [prot.co.kr](https://github.com/PROT-PROJECT/prot.co.kr) 입니다.

---

## 구조

```
Web / App ──REST──→ Laravel 13 ──→ MySQL 8 (로컬/테스트는 SQLite)
    │                  │ ├─ Queue (알림, 푸시)
    └── WebSocket ─────┘ ├─ Scheduler (매분 schedule:run)
        (Reverb)         └─ S3 (사진), Firebase (푸시), 토스 (결제)
```

```
routes/api.php      API 라우트
app/Http            컨트롤러, 요청 검증
app/Models          모델 (Center, Lesson, PtBooking, Payment, Coupon …)
app/Services        비즈니스 로직
app/Console/Commands  스케줄 작업 (구독 결제, 쿠폰·포인트 만료, 레슨 알림 …)
app/Jobs, Events, Listeners  큐 작업과 이벤트
database/migrations 마이그레이션 (이미 올라간 것은 고치지 않음)
tests/Feature       기능 테스트
```

## 시작하기

필요: PHP 8.5, Composer

```bash
composer install
cp env.example .env && php artisan key:generate && php artisan jwt:secret
php artisan migrate:fresh --seed     # 데모 데이터 (SQLite)
php artisan serve --port=8100
php artisan reverb:start --port=8180 # 채팅
```

- 로그인: 회원·트레이너는 시더의 휴대폰 번호 + 인증번호 `123456`(운영이 아니면 고정), 대표 `owner@naver.com`, 관리자 `admin@naver.com` (비밀번호는 시더 참고)
- 사진은 `storage/app/public`

## 테스트

```bash
php -d memory_limit=2G vendor/bin/phpunit
```

`artisan test` 는 메모리가 모자라 멈춥니다. 테스트는 SQLite 라 MySQL 에서만 나는 문제는 잡지 못합니다.

## 브랜치와 PR

- 항상 `origin/dev` 에서 새 브랜치 → PR(base `dev`). **`dev`, `main` 에 직접 push 하지 않습니다.**
- `main` 으로 가는 PR 은 `dev` 에서만 올릴 수 있습니다 (CI `Gate` 가 검사).
- 커밋 메시지: `feat: 한 일을 한국어로`
- DB 를 바꾸면 새 마이그레이션을 만들고, 서버 변경은 `tests/Feature` 에 테스트를 넣습니다.
- API 필드, 경로는 화면이 따로 배포되므로 바로 지우거나 이름을 바꾸지 않습니다.

## CI / 배포

| 워크플로 | 시점 | 내용 |
|----------|------|------|
| `ci.yml` | PR (`dev`, `main` 대상) | **Gate**: main PR 은 dev 에서만, `.env` 커밋 검사 · **API**: PHPUnit |
| `deploy-dev.yml` | `dev` push | 개발 서버 배포 (api.dev.prot.co.kr), `migrate --force` 포함 |
| `deploy-prod.yml` | `main` push | 운영 서버 배포 (api.prot.co.kr), `migrate --force` 포함. Reverb `/up` 이 안 되면 실패 |

`dev`/`main` push 는 마이그레이션까지 바로 돌기 때문에 PR 의 CI 가 배포 전 유일한 검사입니다. `main` 브랜치 보호에서 `Gate`, `API` 를 필수 체크로 걸어 두세요.
