<?php

class ValidationException extends RuntimeException
{
    // Remove typed properties for PHP 5.6–7.4 compatibility
    private $errors;

    public function __construct(array $errors)
    {
        parent::__construct('Validation failed.');
        $this->errors = $errors;
    }

    // Remove return type hint for PHP 5.6–7.0 compatibility
    public function getErrors()
    {
        return $this->errors;
    }
}
