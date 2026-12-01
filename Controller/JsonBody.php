<?php

namespace Kanboard\Plugin\Reckoner\Controller;

use Kanboard\Plugin\Reckoner\Model\Limits;
use stdClass;
use UnexpectedValueException;

trait JsonBody
{
    /** @throws UnexpectedValueException with the HTTP status as its code */
    protected function jsonBody(): array
    {
        $body = $this->readJsonInput(Limits::BODY_MAX_BYTES + 1);
        if (strlen($body) > Limits::BODY_MAX_BYTES) {
            throw new UnexpectedValueException(t('Request body is too large.'), 413);
        }

        $decoded = json_decode($body, false, 4);
        if (!$decoded instanceof stdClass) {
            throw new UnexpectedValueException(t('Invalid JSON body.'), 400);
        }
        if (!$this->token->validateReusableCSRFToken($decoded->csrf_token ?? null)) {
            throw new UnexpectedValueException(t('Access Forbidden'), 403);
        }

        $fields = get_object_vars($decoded);
        unset($fields['csrf_token']);

        return $fields;
    }

    protected function readJsonInput(int $maxBytes): string
    {
        $body = file_get_contents('php://input', false, null, 0, $maxBytes);
        return $body === false ? '' : $body;
    }
}
