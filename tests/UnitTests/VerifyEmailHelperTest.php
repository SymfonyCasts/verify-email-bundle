<?php

/*
 * This file is part of the SymfonyCasts VerifyEmailBundle package.
 * Copyright (c) SymfonyCasts <https://symfonycasts.com/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyCasts\Bundle\VerifyEmail\Tests\UnitTests;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\HttpFoundation\Exception\ExpiredSignedUriException;
use Symfony\Component\HttpFoundation\Exception\UnverifiedSignedUriException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\HttpKernel\UriSigner as LegacyUriSigner;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;
use SymfonyCasts\Bundle\VerifyEmail\Exception\ExpiredSignatureException;
use SymfonyCasts\Bundle\VerifyEmail\Exception\InvalidSignatureException;
use SymfonyCasts\Bundle\VerifyEmail\Exception\WrongEmailVerifyException;
use SymfonyCasts\Bundle\VerifyEmail\Generator\VerifyEmailTokenGenerator;
use SymfonyCasts\Bundle\VerifyEmail\Util\VerifyEmailQueryUtility;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelper;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

/**
 * @author Jesse Rushlow <jr@rushlow.dev>
 * @author Ryan Weaver   <ryan@symfonycasts.com>
 *
 * @group time-sensitive
 */
final class VerifyEmailHelperTest extends TestCase
{
    private $mockRouter;
    private MockObject $mockSigner;
    private $mockQueryUtility;
    private $tokenGenerator;

    protected function setUp(): void
    {
        ClockMock::register(VerifyEmailHelper::class);

        $this->mockRouter = $this->createMock(RouterInterface::class);
        if (class_exists(UriSigner::class)) {
            $this->mockSigner = $this->createMock(UriSigner::class);
        } else {
            $this->mockSigner = $this->createMock(LegacyUriSigner::class);
        }
        $this->mockQueryUtility = $this->createMock(VerifyEmailQueryUtility::class);
        $this->tokenGenerator = $this->createMock(VerifyEmailTokenGenerator::class);
    }

    /**
     * @legacy - Remove annotation in 2.0
     *
     * @group legacy
     */
    public function testSignatureIsGenerated(): void
    {
        $expires = time() + 3600;

        $expectedSignedUrl = \sprintf('/verify?expires=%s&signature=1234&token=hashedToken', $expires);

        $this->tokenGenerator
            ->expects($this->once())
            ->method('createToken')
            ->with('1234', 'jr@rushlow.dev')
            ->willReturn('hashedToken')
        ;

        $this->mockRouter
            ->expects($this->once())
            ->method('generate')
            ->with('app_verify_route', ['token' => 'hashedToken', 'expires' => $expires])
            ->willReturn(\sprintf('/verify?expires=%s&token=hashedToken', $expires))
        ;

        $expectedSignArgs = [\sprintf('/verify?expires=%s&token=hashedToken', $expires)];

        if (method_exists($this->mockSigner, 'verify')) {
            // signers that can tell an expired link from a tampered one receive the expiry
            $expectedSignArgs[] = $expires;
        }

        $this->mockSigner
            ->expects($this->once())
            ->method('sign')
            ->with(...$expectedSignArgs)
            ->willReturn($expectedSignedUrl)
        ;

        $helper = $this->getHelper();
        $components = $helper->generateSignature('app_verify_route', '1234', 'jr@rushlow.dev');

        self::assertSame($expectedSignedUrl, $components->getSignedUrl());
    }

    public function routerContextProvider(): \Generator
    {
        yield 'default http port' => [new RequestContext('', 'GET', 'example.com', 'http'), 'http://example.com'];
        yield 'custom http port' => [new RequestContext('', 'GET', 'example.com', 'http', 8000), 'http://example.com:8000'];
        yield 'default https port' => [new RequestContext('', 'GET', 'example.com', 'https'), 'https://example.com'];
        yield 'custom https port' => [new RequestContext('', 'GET', 'example.com', 'https', 80, 8443), 'https://example.com:8443'];
        yield 'context without a host' => [new RequestContext('', 'GET', ''), ''];
    }

    /**
     * @legacy - Remove annotation in 2.0
     *
     * @dataProvider routerContextProvider
     *
     * @group legacy
     */
    public function testSignatureWithoutHostIsGeneratedFromThePathAndTheContextHost(RequestContext $context, string $expectedPrefix): void
    {
        $expires = time() + 3600;

        $signedPath = \sprintf('/verify?expires=%s&signature=1234&token=hashedToken', $expires);
        $expectedSignedUrl = $expectedPrefix.$signedPath;

        $this->mockRouter
            ->method('getContext')
            ->willReturn($context)
        ;

        $this->tokenGenerator
            ->expects($this->once())
            ->method('createToken')
            ->with('1234', 'jr@rushlow.dev')
            ->willReturn('hashedToken')
        ;

        $this->mockRouter
            ->expects($this->once())
            ->method('generate')
            ->with('app_verify_route', ['token' => 'hashedToken', 'expires' => $expires])
            ->willReturn(\sprintf('/verify?expires=%s&token=hashedToken', $expires))
        ;

        $expectedSignArgs = [\sprintf('/verify?expires=%s&token=hashedToken', $expires)];

        if (method_exists($this->mockSigner, 'verify')) {
            // signers that can tell an expired link from a tampered one receive the expiry
            $expectedSignArgs[] = $expires;
        }

        $this->mockSigner
            ->expects($this->once())
            ->method('sign')
            ->with(...$expectedSignArgs)
            ->willReturn($signedPath)
        ;

        $helper = $this->getHelper(signWithoutHost: true);
        $components = $helper->generateSignature('app_verify_route', '1234', 'jr@rushlow.dev');
        self::assertSame($expectedSignedUrl, $components->getSignedUrl());
    }

    /** @group legacy */
    public function testValidationThrowsEarlyOnInvalidSignature(): void
    {
        $signedUrl = '/verify?expires=1&signature=1234%token=xyz';

        $this->expectSignatureCheck('check', $signedUrl, false);

        $this->mockQueryUtility
            ->expects($this->never())
            ->method('getExpiryTimestamp')
        ;

        $this->mockQueryUtility
            ->expects($this->never())
            ->method('getTokenFromQuery')
        ;

        $this->tokenGenerator
            ->expects($this->never())
            ->method('createToken')
        ;

        $helper = $this->getHelper();

        $this->expectException(InvalidSignatureException::class);

        $helper->validateEmailConfirmation($signedUrl, '1234', 'jr@rushlow.dev');
    }

    /**
     * The signer reports an expired URI as expired (http-foundation 7.3+): the helper has to keep
     * that meaning instead of turning it into an invalid signature.
     *
     * @group legacy
     */
    public function testExpiredSignatureReportedByTheSignerIsRethrownAsExpired(): void
    {
        /** @legacy - Remove conditional in 2.0 */
        if (!method_exists($this->mockSigner, 'verify')) {
            $this->markTestSkipped('Requires symfony/http-foundation 7.3+');
        }

        $signedUrl = '/verify?expires=1&signature=1234&token=xyz';

        $this->mockSigner
            ->expects($this->once())
            ->method('verify')
            ->with($signedUrl)
            ->willThrowException(new ExpiredSignedUriException())
        ;

        $this->mockQueryUtility
            ->expects($this->never())
            ->method('getExpiryTimestamp')
        ;

        $this->tokenGenerator
            ->expects($this->never())
            ->method('createToken')
        ;

        $this->expectException(ExpiredSignatureException::class);

        $helper = $this->getHelper();
        $helper->validateEmailConfirmation($signedUrl, '1234', 'jr@rushlow.dev');
    }

    public function testValidationFromRequestKeepsTheBaseUrlWhenSignedWithoutHost(): void
    {
        /** @legacy - Remove conditional in 2.0 */
        if (!class_exists(UriSigner::class)) {
            $this->markTestSkipped('Requires symfony/http-foundation 6.4+');
        }

        $request = Request::create('/index.php/verify?expires=1&signature=1234&token=xyz', 'GET', [], [], [], [
            'SCRIPT_FILENAME' => '/var/www/public/index.php',
            'SCRIPT_NAME' => '/index.php',
        ]);

        // the generated path includes the base url, so the check has to keep it.
        $this->expectSignatureCheck('check', '/index.php/verify?expires=1&signature=1234&token=xyz', false);

        $helper = $this->getHelper(signWithoutHost: true);

        $this->expectException(InvalidSignatureException::class);

        $helper->validateEmailConfirmationFromRequest($request, '1234', 'jr@rushlow.dev');
    }

    public function testValidationFromRequestChecksThePathWhenSignedWithoutHost(): void
    {
        /** @legacy - Remove conditional in 2.0 */
        if (!class_exists(UriSigner::class)) {
            $this->markTestSkipped('Requires symfony/http-foundation 6.4+');
        }

        $path = '/verify?expires=1&signature=1234&token=xyz';

        // Not checkRequest(): that would rebuild the absolute URI the signature was never made over.
        $this->expectSignatureCheck('check', $path, false);

        $this->mockSigner
            ->expects($this->never())
            ->method('checkRequest')
        ;

        $this->tokenGenerator
            ->expects($this->never())
            ->method('createToken')
        ;

        $helper = $this->getHelper(signWithoutHost: true);

        $this->expectException(InvalidSignatureException::class);

        $helper->validateEmailConfirmationFromRequest(Request::create($path), '1234', 'jr@rushlow.dev');
    }

    /** @group legacy */
    public function testExceptionThrownWithExpiredSignature(): void
    {
        $timestamp = (new \DateTimeImmutable('-1 seconds'))->getTimestamp();
        $signedUrl = '/?expires='.$timestamp;

        $this->expectSignatureCheck('check', $signedUrl, true);

        $this->mockQueryUtility
            ->expects($this->once())
            ->method('getExpiryTimestamp')
            ->with($signedUrl)
            ->willReturn($timestamp)
        ;

        $this->expectException(ExpiredSignatureException::class);

        $helper = $this->getHelper();
        $helper->validateEmailConfirmation($signedUrl, '1234', 'jr@rushlow.dev');
    }

    /** @group legacy */
    public function testValidationThrowsWithInvalidToken(): void
    {
        $signedUrl = '/verify?token=badToken';

        $this->expectSignatureCheck('check', $signedUrl, true);

        $this->mockQueryUtility
            ->expects($this->once())
            ->method('getExpiryTimestamp')
            ->with($signedUrl)
            ->willReturn(9999999999999999)
        ;

        $this->tokenGenerator
            ->expects($this->once())
            ->method('createToken')
            ->with('1234', 'jr@rushlow.dev')
            ->willReturn(base64_encode(hash_hmac('sha256', 'data', 'foo', true)))
        ;

        $this->mockQueryUtility
            ->expects($this->once())
            ->method('getTokenFromQuery')
            ->with($signedUrl)
            ->willReturn('badToken')
        ;

        $this->expectException(WrongEmailVerifyException::class);

        $helper = $this->getHelper();
        $helper->validateEmailConfirmation($signedUrl, '1234', 'jr@rushlow.dev');
    }

    public function testValidationWithRequestThrowsEarlyOnInvalidSignature(): void
    {
        /** @legacy - Remove conditional in 2.0 */
        if (!class_exists(UriSigner::class)) {
            $this->markTestSkipped('Requires symfony/http-foundation 6.4+');
        }

        $request = Request::create('/verify?expires=1&signature=1234%token=xyz');

        $this->expectSignatureCheck('checkRequest', $request, false);

        $this->tokenGenerator
            ->expects($this->never())
            ->method('createToken')
        ;

        $helper = $this->getHelper();

        $this->expectException(InvalidSignatureException::class);

        $helper->validateEmailConfirmationFromRequest($request, '1234', 'jr@rushlow.dev');
    }

    public function testExceptionThrownWithExpiredSignatureFromRequest(): void
    {
        /** @legacy - Remove conditional in 2.0 */
        if (!class_exists(UriSigner::class)) {
            $this->markTestSkipped('Requires symfony/http-foundation 6.4+');
        }

        $timestamp = (new \DateTimeImmutable('-1 seconds'))->getTimestamp();
        $signedUrl = '/?expires='.$timestamp;

        $request = Request::create($signedUrl);

        $this->expectSignatureCheck('checkRequest', $request, true);

        $this->expectException(ExpiredSignatureException::class);

        $helper = $this->getHelper();
        $helper->validateEmailConfirmationFromRequest($request, '1234', 'jr@rushlow.dev');
    }

    public function testValidationFromRequestThrowsWithInvalidToken(): void
    {
        /** @legacy - Remove conditional in 2.0 */
        if (!class_exists(UriSigner::class)) {
            $this->markTestSkipped('Requires symfony/http-foundation 6.4+');
        }

        $request = Request::create('/verify?expires=99999999999999&token=badToken');

        $this->expectSignatureCheck('checkRequest', $request, true);

        $this->tokenGenerator
            ->expects($this->once())
            ->method('createToken')
            ->with('1234', 'jr@rushlow.dev')
            ->willReturn(base64_encode(hash_hmac('sha256', 'data', 'foo', true)))
        ;

        $this->expectException(WrongEmailVerifyException::class);

        $helper = $this->getHelper();
        $helper->validateEmailConfirmationFromRequest($request, '1234', 'jr@rushlow.dev');
    }

    /**
     * Expects the signature check the helper performs: verify() with modern signers (http-foundation
     * 7.3+), the boolean check()/checkRequest() methods with the ones that predate it.
     */
    private function expectSignatureCheck(string $legacyMethod, Request|string $uri, bool $valid): void
    {
        if (method_exists($this->mockSigner, 'verify')) {
            $expectation = $this->mockSigner
                ->expects($this->once())
                ->method('verify')
                ->with($uri)
            ;

            if (!$valid) {
                $expectation->willThrowException(new UnverifiedSignedUriException());
            }

            return;
        }

        $this->mockSigner
            ->expects($this->once())
            ->method($legacyMethod)
            ->with($uri)
            ->willReturn($valid)
        ;
    }

    private function getHelper(bool $signWithoutHost = false): VerifyEmailHelperInterface
    {
        return new VerifyEmailHelper($this->mockRouter, $this->mockSigner, $this->mockQueryUtility, $this->tokenGenerator, 3600, $signWithoutHost);
    }
}
