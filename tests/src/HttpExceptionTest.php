<?php

declare(strict_types=1);

namespace Tests\PHPCensor;

use Exception;
use PHPCensor\Exception\HttpException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversNothing]
class HttpExceptionTest extends TestCase
{
    public function testHttpExceptionIsException(): void
    {
        $ex = new HttpException();
        $this->assertInstanceOf(Exception::class, $ex);
    }

    public function testHttpException(): void
    {
        try {
            throw new HttpException('Test');
        } catch (HttpException $ex) {
            $this->assertTrue('Test' === $ex->getMessage());
            $this->assertTrue(500 === $ex->getErrorCode());
            $this->assertTrue('Internal Server Error' === $ex->getStatusMessage());
            $this->assertTrue('HTTP/1.1 500 Internal Server Error' === $ex->getHttpHeader());
        }
    }

    public function testBadRequestException(): void
    {
        try {
            throw new HttpException\BadRequestException('Test');
        } catch (HttpException $ex) {
            $this->assertTrue(400 === $ex->getErrorCode());
            $this->assertTrue('Bad Request' === $ex->getStatusMessage());
        }
    }

    public function testForbiddenException(): void
    {
        try {
            throw new HttpException\ForbiddenException('Test');
        } catch (HttpException $ex) {
            $this->assertTrue(403 === $ex->getErrorCode());
            $this->assertTrue('Forbidden' === $ex->getStatusMessage());
        }
    }

    public function testNotAuthorizedException(): void
    {
        try {
            throw new HttpException\NotAuthorizedException('Test');
        } catch (HttpException $ex) {
            $this->assertTrue(401 === $ex->getErrorCode());
            $this->assertTrue('Not Authorized' === $ex->getStatusMessage());
        }
    }

    public function testNotFoundException(): void
    {
        try {
            throw new HttpException\NotFoundException('Test');
        } catch (HttpException $ex) {
            $this->assertTrue(404 === $ex->getErrorCode());
            $this->assertTrue('Not Found' === $ex->getStatusMessage());
        }
    }

    public function testServerErrorException(): void
    {
        try {
            throw new HttpException\ServerErrorException('Test');
        } catch (HttpException $ex) {
            $this->assertTrue(500 === $ex->getErrorCode());
            $this->assertTrue('Internal Server Error' === $ex->getStatusMessage());
        }
    }
}
