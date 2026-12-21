<?php

namespace App\Http\Requests;

use App\Enums\BodyPart;
use App\Enums\RoutineDifficulty;

class RoutineRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'trainer_id' => ['nullable', 'integer'],
                'center_user_id' => ['nullable', 'integer'],
                'body_part' => ['nullable', BodyPart::ruleIn()],
                'difficulty' => ['nullable', RoutineDifficulty::ruleIn()],
                'is_draft' => ['nullable', 'boolean'],
                'word' => ['nullable', 'string', 'max:500'],
                'started_at' => ['nullable', 'date'],
                'ended_at' => ['nullable', 'date'],
                'order_by' => ['nullable', 'in:id,title,created_at'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function update()
    {
        if ($this->isAdmin) {
            $savedRule = $this->resolve(!$this->route('routine')->is_draft);

            return [
                'title' => ['required', 'string', 'max:50'],
                'body_part' => [$savedRule, BodyPart::ruleIn()],
                'difficulty' => [$savedRule, RoutineDifficulty::ruleIn()],
                'target_minutes' => [$savedRule, 'integer', 'min:1', 'max:999'],
            ];
        }

        return [];
    }

    public function destroy()
    {
        if ($this->isAdmin) {
            return [
                'ids' => ['required', 'array'],
                'ids.*' => ['required', 'integer'],
            ];
        }

        return [];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
