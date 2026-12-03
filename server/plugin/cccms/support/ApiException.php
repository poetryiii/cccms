<?php

declare(strict_types=1);

namespace plugin\cccms\support;

use RuntimeException;

/**
 * 业务 / 鉴权异常，统一由 ExceptionHandler 渲染为 Result 结构。
 *
 * `$code` 必须是 {@see ErrorCode} 里登记的**业务码**（不是 HTTP 状态）：
 *   throw new ApiException('用户名已存在', ErrorCode::USERNAME_EXISTS);
 * HTTP 状态由 Result / ErrorCode::http() 推导，抛异常时不再关心状态码。
 */
class ApiException extends RuntimeException
{
    /**
     * @var array<string, mixed>
     */
    private array $data;

    /** @param array<string, mixed> $data */
    public function __construct(string $message, int $code = ErrorCode::INTERNAL_ERROR, array $data = [])
    {
        parent::__construct($message, $code);
        $this->data = $data;
    }

    /**
     * 语义化构造：ApiException::of(ErrorCode::PARAM_INVALID, 'xxx 必填')
     *
     * @param array<string, mixed> $data
     */
    public static function of(int $code, string $message, array $data = []): self
    {
        return new self($message, $code, $data);
    }

    /** @return array<string, mixed> */
    public function getData(): array
    {
        return $this->data;
    }
}
