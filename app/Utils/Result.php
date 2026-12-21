<?php

namespace App\Utils;
use ReturnTypeWillChange;

final readonly class Result implements \JsonSerializable
{
    private function __construct(
        private bool    $success,
        private ?string $message,
        private mixed   $data,
    )
    {
    }

    public static function success(?string $message = null, mixed $data = null): self
    {
        return new self(true, $message, $data);
    }

    public static function failed(?string $message = null, mixed $data = null): self
    {
        return new self(false, $message, $data);
    }

    public function isSuccess(): bool
    {
        return $this->success;
    }

    public function isFailed(): bool
    {
        return !$this->success;
    }

    public function getMessage(): ?string
    {
        return $this->message;
    }

    public function getData(): mixed
    {
        return $this->data;
    }

    public function toResponse(int $status = 403, array $headers = []): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            "message" => $this->message,
            'status_code' => $status
        ], $status, $headers);
    }

    public static function fromArray(array $data): self
    {
        return new self(
            $data['success'],
            $data['message'],
            $data['data']
        );
    }

    public function toArray(): array
    {
        return [
            'success' => $this->success,
            'message' => $this->message,
            'data' => $this->data,
        ];
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}