<?php

namespace Tests\Unit\OrderRequests;

use PayNL\Sdk\Model\Pay\PayOrder;
use PayNL\Sdk\Model\Request\OrderStatusRequest;
use PHPUnit\Framework\TestCase;

class OrderStatusRequestTest extends TestCase
{
    /**
     * @return void
     */
    public function testConstructorInitializesCorrectly(): void
    {
        $orderId = '3729920694Xb647c';
        $request = new OrderStatusRequest($orderId);
        $this->assertEquals(['transactionId' => $orderId], $request->getPathParameters());
    }

    /**
     * @return void
     */
    public function testGetPathParameters(): void
    {
        $orderId = '50806105020X3481';
        $request = new OrderStatusRequest($orderId);

        $expected = ['transactionId' => $orderId];
        $this->assertEquals($expected, $request->getPathParameters());
    }

    /**
     * @return void
     */
    public function testGetBodyParametersReturnsEmptyArray(): void
    {
        $orderId = '50806105020X3481';
        $request = new OrderStatusRequest($orderId);

        $this->assertEquals([], $request->getBodyParameters());
    }

    /**
     * @return void
     * @throws \PHPUnit\Framework\MockObject\Exception
     * @throws \PayNL\Sdk\Exception\PayException
     */
    public function testStartReturnsPayOrder(): void
    {
        $orderId = '3729920694Xb647c';

        $mockPayOrder = $this->createMock(PayOrder::class);

        $request = $this->getMockBuilder(OrderStatusRequest::class)
            ->setConstructorArgs([$orderId])
            ->onlyMethods(['start'])
            ->getMock();

        $request->method('start')->willReturn($mockPayOrder);

        $result = $request->start();

        $this->assertInstanceOf(PayOrder::class, $result);
    }
}
