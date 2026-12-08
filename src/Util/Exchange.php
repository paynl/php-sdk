<?php

declare(strict_types=1);

namespace PayNL\Sdk\Util;

use PayNL\Sdk\Config\Config;
use PayNL\Sdk\Model\Amount;
use PayNL\Sdk\Util\ExchangeResponse;
use PayNL\Sdk\Model\Request\OrderStatusRequest;
use PayNL\Sdk\Model\Pay\PayStatus;
use PayNL\Sdk\Model\Pay\PayOrder;
use PayNL\Sdk\Model\Pay\PayLoad;
use PayNL\Sdk\Exception\PayException;
use Exception;
use PayNL\Sdk\Model\Request\TransactionStatusRequest;

/**
 * Class Signing
 *
 * @package PayNL\Sdk\Util
 */
class Exchange
{
    public const ERROR_EMPTY_PAYLOAD = 8001;
    public const ERROR_EMPTY_PAYLOAD_INCOMPLETE = 8002;
    public const ERROR_EMPTY_CONFIG = 8003;
    public const ERROR_PAYLOAD_OBJECT = 8004;
    public const ERROR_ACTION_FAULT = 8005;
    public const ERROR_PAYLOAD_VALIDATION = 8006;
    public const ERROR_API_RETRIEVAL = 8007;

    private PayLoad $payload;
    private ?array $custom_payload;
    private mixed $headers;
    private string $gmsReferenceKey = 'extra1';

    /**
     * @return string
     */
    public function getGmsReferenceKey(): string
    {
        return $this->gmsReferenceKey;
    }

    /**
     * Specifies the field to use for order retrieval when older exchange types, such as refunds, provide the order ID in a non-standard field(extra1).
     * @param mixed $key
     * @return $this
     */
    public function setGmsReferenceKey($key): self
    {
        $this->gmsReferenceKey = $key;
        return $this;
    }

    /**
     * @param array|null $payload
     */
    public function __construct(?array $payload = null)
    {
        $this->custom_payload = $payload;
    }

    /**
     * @param boolean $includeAuth If yes, treat authorize as "paid".
     * @return boolean
     * @throws PayException
     */
    public function eventPaid(bool $includeAuth = false): bool
    {
        $action = $this->getAction();

        if ($action === PayStatus::EVENT_PAID) {
            return true;
        }

        return $includeAuth && $action === PayStatus::EVENT_AUTHORISED;
    }

    /**
     * @return boolean
     * @throws PayException
     */
    public function eventChargeback(): bool
    {
        return substr($this->getAction(), 0, 10) === PayStatus::EVENT_CHARGEBACK;
    }

    /**
     * @return boolean
     * @throws PayException
     */
    public function eventRefund()
    {
        return substr($this->getAction(), 0, 6) === PayStatus::EVENT_REFUND;
    }

    /**
     * @return boolean
     * @throws PayException
     */
    public function eventCapture()
    {
        return $this->getAction() == PayStatus::EVENT_CAPTURE;
    }

    /**
     * Set your exchange response in the end of your exchange processing
     *
     * @param boolean $result
     * @param string  $message
     * @param boolean $returnOutput
     * @return false|string|void
     */
    public function setResponse(bool $result, string $message, bool $returnOutput = false)
    {
        $message = ucfirst(strtolower($message));

        if ($this->isSignExchange() === true) {
            $response = json_encode(['result' => $result, 'description' => $message]);
        } else {
            $response = ($result === true ? 'TRUE' : 'FALSE') . '| ' . $message;
        }

        if ($returnOutput === true) {
            return $response;
        } else {
            echo $response;
            exit();
        }
    }

    /**
     * @param \PayNL\Sdk\Util\ExchangeResponse $e
     * @param boolean                          $returnOutput
     * @return false|string|null
     */
    public function setExchangeResponse(ExchangeResponse $e, bool $returnOutput = false)
    {
        return $this->setResponse($e->getResult(), $e->getMessage(), $returnOutput);
    }


    /**
     * Retrieve payload with exception handling.
     *
     * @return PayLoad
     * @throws PayException
     */
    private function getSafePayload(): PayLoad
    {
        try {
            return $this->getPayload();
        } catch (\Throwable $e) {
            throw new PayException('Could not retrieve payload: ' . $e->getMessage(), 0, 0);
        }
    }
    /**
     * @return boolean
     */
    public function isFastCheckout(): bool
    {
        return $this->getSafePayload()->isFastCheckout();
    }

    /**
     * @return string
     * @throws PayException
     */
    public function getAction(): string
    {
        return strtolower($this->getSafePayload()->getAction());
    }

    /**
     * @return string
     * @throws PayException
     */
    public function getReference(): string
    {
        return $this->getSafePayload()->getReference();
    }

    /**
     * @return string
     * @throws PayException
     */
    public function getPayOrderId(): string
    {
        return $this->getSafePayload()->getPayOrderId();
    }


    /**
     * @param array $request
     * @return array
     */
    private function legacyReturn(array $request)
    {
        $action = $request['action'] ?? null;
        $paymentProfile = $request['payment_profile_id'] ?? null;
        $payOrderId = $request['order_id'] ?? '';
        $orderId = $request['extra1'] ?? null;
        $reference = $request[$this->getGmsReferenceKey()] ?? null;

        return [$action, $paymentProfile, $payOrderId, $orderId, $reference];
    }

    /**
     * @param boolean $signed Read the raw body only.
     * @return PayLoad
     * @throws Exception
     */
    public function getPayLoad(bool $signed = false)
    {
        $signed = $signed || $this->isSignExchange();

        if (!$signed && !empty($this->payload)) {
            # Payload already initilized, then return payload.
            return $this->payload;
        }

        if ($signed) {
            $request = json_decode(file_get_contents('php://input'), true, 512, JSON_BIGINT_AS_STRING);
            if (!is_array($request) || empty($request)) {
                throw new Exception('Empty or invalid signed payload', Exchange::ERROR_PAYLOAD_VALIDATION);
            }
        } elseif (!empty($this->custom_payload)) {
            # In case a payload has been provided, use that one.
            $request = $this->custom_payload;
        } else {
            $request = array_merge($_GET, $_POST);
            if (empty($request)) {
                throw new Exception('Empty payload', Exchange::ERROR_EMPTY_PAYLOAD);
            }
        }

        $action = $request['action'] ?? null;

        if (!empty($action)) {
            # The argument "action" tells us this is GMS
            [$action, $paymentProfile, $payOrderId, $orderId, $reference] = $this->legacyReturn($request);
        } else {
            # TGU
            if (isset($request['object'])) {
                $tguData['object'] = $request['object'];
            } else {
                $rawBody = file_get_contents('php://input');
                if (empty(trim($rawBody))) {
                    throw new Exception('Empty or incomplete payload', Exchange::ERROR_EMPTY_PAYLOAD_INCOMPLETE);
                }
                $tguData = json_decode($rawBody, true, 512, JSON_BIGINT_AS_STRING);
            }

            if (empty($tguData['object'])) {
                throw new Exception('Payload error: object empty', Exchange::ERROR_PAYLOAD_OBJECT);
            }

            if (!isset($tguData['type']) && isset($tguData['action'])) {
                # Legacy call,
                [$action, $paymentProfile, $payOrderId, $orderId, $reference] = $this->legacyReturn($tguData);
            } else {
                foreach (($tguData['object']['payments'] ?? []) as $payment) {
                    $ppid = $payment['paymentMethod']['id'] ?? null;
                }
                $paymentProfile = $ppid ?? '';
                $type = $tguData['object']['type'] ?? '';
                $payOrderId = $tguData['object']['orderId'] ?? '';
                $internalStateId = (int)($tguData['object']['status']['code'] ?? 0);

                $internalStateName = $tguData['object']['status']['action'] ?? '';
                $orderId = $tguData['object']['reference'] ?? '';

                $action = in_array($internalStateId, [PayStatus::PAID, PayStatus::AUTHORIZE]) ? 'new_ppt' : $internalStateName;

                $reference = $tguData['object']['reference'] ?? '';
                $checkoutData = $tguData['object']['checkoutData'] ?? null;

                $amount = $tguData['object']['amount']['value'] ?? '';
                $currency = $tguData['object']['amount']['currency'] ?? '';
                $amountCap = $tguData['object']['capturedAmount']['value'] ?? '';
                $amountAuth = $tguData['object']['authorizedAmount']['value'] ?? '';
            }
        }

        $this->payload = new PayLoad([
            'type' => $type ?? '',
            'amount' => $amount ?? null,
            'currency' => $currency ?? '',
            'amount_cap' => $amountCap ?? null,
            'amount_auth' => $amountAuth ?? null,
            'reference' => $reference,
            'action' => strtolower($action),
            'payment_profile' => $paymentProfile ?? null,
            'pay_order_id' => $payOrderId,
            'order_id' => $orderId,
            'internal_state_id' => $internalStateId ?? 0,
            'internal_state_name' => $internalStateName ?? null,
            'checkout_data' => $checkoutData ?? null,
            'full_payload' => $tguData ?? $request
        ]);

        return $this->payload;
    }

    /**
     * Processes the exchange request and returns a PayOrder object with the correct payment state.
     *
     * @param Config|null $config Optional configuration object. If not provided, default config is used.
     * @return PayOrder
     * @throws Exception If signing fails or order status cannot be retrieved.
     */
    public function process(?Config $config = null): PayOrder
    {
        if (empty($config)) {
            $config = Config::getConfig();
        }

        if (empty($config->getUsername()) || empty($config->getPassword())) {
            throw new Exception('Process failed, config not set', Exchange::ERROR_EMPTY_CONFIG);
        }

        if ($this->isSignExchange()) {
            $signingResult = $this->checkSignExchange($config->getUsername(), $config->getPassword());

            if ($signingResult === true) {
                paydbg('signingResult true');
                $payload = $this->getPayload(true);
                $payOrder = new PayOrder($payload->getFullPayLoad());
                $payOrder->setReference($payload->getReference());
                $payOrder->setOrderId($payload->getPayOrderId());
                $payOrder->setAmount(new Amount($payload->getAmount(), $payload->getCurrency()));
                $payOrder->setType($payload->getType());
            } else {
                throw new Exception('Signing request failed');
            }

            # Return with correct status code; otherwise, proceed with API call to retrieve status.
            if ($payOrder->getStatusCode() != 0) {
                return $payOrder;
            }
        } else {
            $payload = $this->getPayload();
        }

        # Continue to retrieve the order status with API call..

        if ($this->getPayloadState($payload) === PayStatus::PENDING) {
            $payOrder = new PayOrder();
            $payOrder->setType($payload->getType());
            $payOrder->setStatusCodeName(PayStatus::PENDING, 'PENDING');
        } else {
            $payOrderId = $payload->getPayOrderId();
            if (empty($payOrderId)) {
                throw new Exception('Missing pay order id in payload');
            }

            $action = $this->getAction();

            $useLegacy = (stripos($action, 'refund') !== false || !$payload->isTguTransaction());

            $request = $useLegacy
                ? new TransactionStatusRequest($payOrderId) # Using TransactionStatusRequest for refunds and backwards compatibility
                : new OrderStatusRequest($payOrderId);

            try {
                try {
                    $payOrder = $request->setConfig($config)->start();

                    if (!$useLegacy && $action === 'new_ppt' && !$payOrder->isPaid() && !$payOrder->isAuthorized()) {
                        # Fallback to legacy platform when retrieved status is neither paid nor authorized
                        # and TransactionStatusRequest above wasn't used.
                        $payOrder = (new TransactionStatusRequest($payOrderId))->setConfig($config)->start();
                    }
                } catch (Exception $exception) {
                    paydbg('Exchange process exception: ' . $exception . '. Trying legacy platform for: ' . $payOrderId);
                    $payOrder = (new TransactionStatusRequest($payOrderId))->setConfig($config)->start();
                }
            } catch (PayException $e) {
                throw new Exception('API Retrieval error: ' . $payOrderId . ' - ' . $e->getFriendlyMessage(), Exchange::ERROR_API_RETRIEVAL, $e);
            } catch (Exception $e) {
                throw new Exception('API-Retrieval error: ' . $payOrderId . ' - ' . $e->getMessage(), Exchange::ERROR_API_RETRIEVAL, $e);
            }

            if ($payOrder->isPending() && $action != PayStatus::EVENT_PENDING) {
                throw new Exception('Unexpected API status `' . $payOrder->getStatusName() . '`. Action: ' . $action, Exchange::ERROR_ACTION_FAULT);
            }
        }

        return $payOrder;
    }

    /**
     * @param mixed $payload
     * @return integer|mixed|null
     */
    private function getPayloadState($payload)
    {
        try {
            $payloadState = (new PayStatus())->get($payload->getInternalStateId());
        } catch (\Throwable $e) {
            $payloadState = null;
        }
        return $payloadState;
    }

    /**
     * @param string $username Token code.
     * @param string $password API Token.
     * @return boolean Returns true if the signing is successful and authorised.
     */
    public function checkSignExchange(string $username = '', string $password = ''): bool
    {
        try {
            if (!$this->isSignExchange()) {
                throw new Exception('No signing exchange');
            }

            if (empty($username) || empty($password)) {
                $config = Config::getConfig();
                $username = (string)$config->getUsername();
                $password = (string)$config->getPassword();
            }

            $headers = $this->getRequestHeaders();
            $tokenCode = trim($headers['signature-keyid'] ?? '');

            if (empty($tokenCode)) {
                throw new Exception('TokenCode empty');
            }
            if ($tokenCode !== $username) {
                throw new Exception('TokenCode invalid');
            }
            $rawBody = file_get_contents('php://input');
            $signature = hash_hmac($headers['signature-algorithm'] ?? 'sha256', $rawBody, $password);

            if (!hash_equals($headers['signature'] ?? '', $signature)) {
                throw new Exception('Signature failed');
            }
        } catch (Exception $e) {
            paydbg('checkSignExchange: ' . $e->getMessage());
            return false;
        }
        return true;
    }

    /**
     * @return boolean
     */
    public function isSignExchange(): bool
    {
        $headers = $this->getRequestHeaders();
        $signingMethod = $headers['signature-method'] ?? null;
        return $signingMethod === 'HMAC';
    }

    /**
     * @return boolean|array|string
     */
    private function getRequestHeaders(): bool|array|string
    {
        if (empty($this->headers)) {
            $headers = [];
            foreach ($_SERVER as $name => $value) {
                if (!is_string($name)) {
                    continue;
                }
                if (str_starts_with($name, 'HTTP_')) {
                    $headers[str_replace('_', '-', substr($name, 5))] = $value;
                    continue;
                }
                if ($name === 'CONTENT_TYPE') {
                    $headers['Content-Type'] = $value;
                    continue;
                }
                if ($name === 'CONTENT_LENGTH') {
                    $headers['Content-Length'] = $value;
                }
            }
            $this->headers = array_change_key_case($headers);
        }
        return $this->headers;
    }
}
