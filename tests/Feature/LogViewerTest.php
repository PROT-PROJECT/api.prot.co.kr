<?php

namespace Tests\Feature;

use Tests\BaseTestCase;

class LogViewerTest extends BaseTestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function 정해둔_키로만_로그_화면을_열_수_있다()
    {
        config(['app.log_viewer_key' => 'test-log-viewer-key']);

        $this->get('/log-viewer')->assertStatus(403);
        $this->get('/log-viewer?key=wrong')->assertStatus(403);
        $this->get('/log-viewer?key[]=test-log-viewer-key')->assertStatus(403);
        $this->get('/log-viewer?key=test-log-viewer-key')->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 키를_정하지_않으면_로그_화면을_열_수_없다()
    {
        foreach ([null, ''] as $key) {
            config(['app.log_viewer_key' => $key]);

            $this->get('/log-viewer')->assertStatus(403);
            $this->get('/log-viewer?key=')->assertStatus(403);
        }
    }
}
