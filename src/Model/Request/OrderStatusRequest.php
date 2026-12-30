<?php

declare(strict_types=1);

namespace PayNL\Sdk\Model\Request;

use PayNL\Sdk\Exception\PayException;
use PayNL\Sdk\Request\RequestData;
use PayNL\Sdk\Model\Pay\PayOrder;
use PayNL\Sdk\Request\RequestInterface;
use PayNL\Sdk\Config\Config;
use PayNL\Sdk\Helpers\StaticCacheTrait;
use PayNL\Sdk\Util\Misc;
use PayNL\Sdk\Util\PayCache;

/**
 * Class OrderStatusRequest
 * Request the status of a transaction using this method.
 *
 * @package PayNL\Sdk\Model\Request
 */
class OrderStatusRequest extends RequestData
{
    use StaticCacheTrait;

    private string $orderId;

    /**
     * @param string $orderId
     * @throws PayException
     */
    public function __construct(string $orderId)
    {
        if (!Misc::isPayOrderId($orderId)) {
            throw new PayException('Invalid Pay. order ID.', Misc::ERROR_INVALID_PAY_ORDER_ID, 0);
        }
        $this->orderId = $orderId;
        parent::__construct('OrderStatus', '/orders/%transactionId%/status', RequestInterface::METHOD_GET);
    }

    /**
     * @return string[]
     */
    public function getPathParameters(): array
    {
        return [
            'transactionId' => $this->orderId
        ];
    }

    /**
     * @return array
     */
    public function getBodyParameters(): array
    {
        return [];
    }

    /**
     * @return PayOrder
     * @throws PayException
     */
    public function start(): PayOrder
    {
        if (!Misc::isTguTransaction($this->orderId)) {
            return (new TransactionStatusRequest($this->orderId))->setConfig($this->config)->start();
        }

        $cacheKey = 'order_status_' . md5(json_encode([$this->config->getUsername(), $this->orderId]));
        $this->config->setCore(Config::TGU1);

        if ($this->config->isCacheEnabled()) {
            if ($this->hasStaticCache($cacheKey)) {
                return $this->getStaticCacheValue($cacheKey);
            }

            $result = (new PayCache(secret: $this->config->getPassword()))->get($cacheKey, function () {
                return parent::start();
            }, 1); // 1 second file caching
        } else {
            return parent::start();
        }

        return $this->staticCache($cacheKey, function () use ($result) {
            return $result;
        });
    }
}
