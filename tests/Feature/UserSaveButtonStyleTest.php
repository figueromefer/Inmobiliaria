<?php

namespace Tests\Feature;

use Tests\TestCase;

class UserSaveButtonStyleTest extends TestCase
{
    public function test_user_form_save_button_has_explicit_visible_styles(): void
    {
        $html = view('users._form', ['errors' => new \Illuminate\Support\ViewErrorBag])->render();
        $this->assertStringContainsString('class="user-save-button">Guardar</button>', $html);
        $this->assertStringContainsString('border:1px solid #854d0e', $html);
        $this->assertStringContainsString('background-color:#a16207; color:#fff', $html);
        $this->assertStringContainsString('.user-save-button:hover { background-color:#854d0e; color:#fff; }', $html);
    }
}
