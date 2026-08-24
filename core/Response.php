<?php

class Response
{
    // No typed properties for PHP 5.6–7.4 compatibility
    private static $statusMessages = array(
        200 => 'OK',
        201 => 'Created',
        202 => 'Accepted',
        204 => 'No Content',
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        406 => 'Not Acceptable',
        422 => 'Unprocessable Entity',
        500 => 'Internal Server Error',
    );

    /**
     * Make the Response callable so controllers can write:
     *
     *   return $response($data);
     *   return $response($data, 201);
     *   return $response(['error' => '...'], 400);
     */
    public function __invoke($data, $status = 200)
    {
        $this->send($data, $status);
    }

    // ── Shorthand helpers ────────────────────────────────────────────────────
    public function ok($data)
    {
        $this->send($data, 200);
    }
    public function created($data)
    {
        $this->send($data, 201);
    }
    public function noContent()
    {
        $this->send(null, 204);
    }
    public function badRequest($data)
    {
        $this->send($data, 400);
    }
    public function unauthorized($data)
    {
        $this->send($data, 401);
    }
    public function forbidden($data)
    {
        $this->send($data, 403);
    }
    public function notFound($data)
    {
        $this->send($data, 404);
    }
    public function error($data)
    {
        $this->send($data, 500);
    }

    // ── Core sender ──────────────────────────────────────────────────────────
    public function send($data, $status = 200)
    {
        $message = isset(self::$statusMessages[$status]) ? self::$statusMessages[$status] : 'Unknown';
        header("HTTP/1.1 {$status} {$message}");
        header('Content-Type: application/json; charset=UTF-8');

        if ($status === 204 || $data === null) {
            exit;
        }

        if (is_array($data) || is_object($data)) {
            echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            echo $data;
        }

        exit;
    }
}
