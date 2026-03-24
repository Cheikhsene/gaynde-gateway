<?php

namespace Gaynde\Http;

class Response
{
    public static function json(array $data, int $code = 200): never
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }

    public static function error(string $message, int $code = 400): never
    {
        self::json(['error' => true, 'message' => $message], $code);
    }

    public static function success(array $data = [], int $code = 200): never
    {
        self::json(array_merge(['error' => false], $data), $code);
    }
}
