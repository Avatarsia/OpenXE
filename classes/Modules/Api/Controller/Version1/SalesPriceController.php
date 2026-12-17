<?php

namespace Xentral\Modules\Api\Controller\Version1;

use Xentral\Modules\Api\Exception\InvalidArgumentException;

class SalesPriceController extends AbstractController
{
    public function validityAction()
    {
        if ($this->getContentType() !== 'json') {
            throw new InvalidArgumentException('Expected application/json');
        }
        $input = $this->getRequestData();
        if (!is_object(json_decode($this->request->getContent()))) {
            throw new InvalidArgumentException('Expected a JSON object');
        }
        $result = $this->getResource()->editValidity($this->getResourceId(), $input);

        return $this->sendResult($result);
    }
}
