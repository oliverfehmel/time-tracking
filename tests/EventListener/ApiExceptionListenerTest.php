<?php

namespace App\Tests\EventListener;

use App\Api\ApiProblem;
use App\Api\ProblemResponseFactory;
use App\EventListener\ApiExceptionListener;
use App\Service\DomainRuleViolation;
use Doctrine\DBAL\Driver\AbstractException as DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Throwable;

/**
 * Every error under /api/v1 becomes an RFC 9457 problem with a machine-readable code and a `detail` translated into
 * the request language (the end-to-end path from Accept-Language is covered by AuthenticationTest).
 */
final class ApiExceptionListenerTest extends KernelTestCase
{
    private BufferingLogger $logger;
    private ApiExceptionListener $listener;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->logger   = new BufferingLogger();
        $this->listener = new ApiExceptionListener(static::getContainer()->get(ProblemResponseFactory::class), $this->logger);
    }

    public function testDomainRuleViolationIsTranslatedIntoTheRequestLanguage(): void
    {
        $violation = new DomainRuleViolation('quota_exceeded', 'absence.request.quota_exceeded', ['already' => 2.5, 'quota' => 30.0, 'requested' => 1.5, 'year' => 2026], propertyPath: 'typeId');

        $en = $this->render($violation, 'en');
        $de = $this->render($violation, 'de');

        self::assertSame(422, $en['status']);
        self::assertSame('quota_exceeded', $en['code']);
        self::assertSame('The quota for 2026 is not sufficient: 2.5 of 30 days are already approved or pending, the new request counts 1.5 days towards it.', $en['detail']);
        self::assertSame('Das Kontingent für 2026 reicht nicht aus: 2,5 von 30 Tagen sind bereits genehmigt oder offen, der neue Antrag zählt dort mit 1,5 Tagen.', $de['detail']);
        self::assertSame([['propertyPath' => 'typeId', 'message' => $de['detail'], 'code' => 'quota_exceeded']], $de['violations']);
    }

    public function testDomainRuleViolationKeepsItsStatus(): void
    {
        $body = $this->render(new DomainRuleViolation('timer_already_running', 'flash.timer_already_running', status: DomainRuleViolation::CONFLICT), 'en');

        self::assertSame(409, $body['status']);
        self::assertSame('Conflict', $body['title']);
        self::assertSame('A timer is already running.', $body['detail']);
        self::assertArrayNotHasKey('violations', $body);
    }

    public function testApiProblemIsTranslatedIntoTheRequestLanguage(): void
    {
        self::assertSame(
            ['type' => 'about:blank', 'title' => 'Forbidden', 'status' => 403, 'code' => 'api_disabled', 'detail' => 'Your organisation has disabled REST API access for you.'],
            $this->render(ApiProblem::forbidden('api_disabled'), 'en'),
        );
        self::assertSame('Die Organisation hat den Zugriff über die REST-API für dich deaktiviert.', $this->render(ApiProblem::forbidden('api_disabled'), 'de')['detail']);
    }

    public function testValidationErrorsListTheViolations(): void
    {
        $violations = new ConstraintViolationList([new ConstraintViolation('Too long.', null, [], null, 'name', 'x', code: 'abc')]);
        $expected   = [['propertyPath' => 'name', 'message' => 'Too long.', 'code' => 'abc']];

        // As thrown by a validator call, and wrapped by #[MapRequestPayload]
        foreach ([new ValidationFailedException('x', $violations), new HttpException(422, 'invalid', new ValidationFailedException('x', $violations))] as $exception) {
            $body = $this->render($exception, 'en');
            self::assertSame(422, $body['status']);
            self::assertSame('validation_failed', $body['code']);
            self::assertSame('The request contains invalid data.', $body['detail']);
            self::assertSame($expected, $body['violations']);
        }
    }

    public function testDatabaseConstraintViolationsAreConflicts(): void
    {
        $driverException = new class ('SQLSTATE[23000]') extends DriverException {};

        $duplicate = $this->render(new UniqueConstraintViolationException($driverException, null), 'en');
        self::assertSame([409, 'duplicate'], [$duplicate['status'], $duplicate['code']]);

        $referenced = $this->render(new ForeignKeyConstraintViolationException($driverException, null), 'de');
        self::assertSame([409, 'still_referenced'], [$referenced['status'], $referenced['code']]);
        self::assertSame('Der Eintrag wird noch verwendet und kann nicht gelöscht werden.', $referenced['detail']);
    }

    /**
     * @return iterable<string, array{Throwable, int, string}>
     */
    public static function httpExceptions(): iterable
    {
        yield 'bad request'            => [new HttpException(400), 400, 'bad_request'];
        yield 'forbidden'              => [new HttpException(403), 403, 'forbidden'];
        yield 'not found'              => [new HttpException(404), 404, 'not_found'];
        yield 'method not allowed'     => [new HttpException(405), 405, 'method_not_allowed'];
        yield 'conflict'               => [new HttpException(409), 409, 'conflict'];
        yield 'unsupported media type' => [new HttpException(415), 415, 'unsupported_media_type'];
        yield 'unmapped status'        => [new HttpException(418, 'teapot'), 418, 'http_error'];
    }

    #[DataProvider('httpExceptions')]
    public function testHttpExceptionsKeepTheirStatus(Throwable $exception, int $status, string $code): void
    {
        $body = $this->render($exception, 'en');

        self::assertSame($status, $body['status']);
        self::assertSame($code, $body['code']);
        self::assertNotSame('', $body['detail']);
        // The translator falls back to German, so a missing English text would not show in the detail
        $catalogue = static::getContainer()->get('translator')->getCatalogue('en');
        self::assertTrue($catalogue->defines('api.problem.' . $code), 'English text for ' . $code);
        self::assertSame($catalogue->get('api.problem.' . $code), $body['detail']);
    }

    public function testHttpExceptionHeadersArePassedOn(): void
    {
        $response = $this->response(new MethodNotAllowedHttpException(['GET', 'PATCH']), 'en');

        self::assertSame(405, $response->getStatusCode());
        self::assertSame('method_not_allowed', json_decode((string) $response->getContent(), true)['code']);
        self::assertSame('GET, PATCH', $response->headers->get('Allow'));
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));
    }

    public function testUnexpectedErrorsAreLoggedButNotDisclosed(): void
    {
        $body = $this->render(new RuntimeException('SQLSTATE: password=hunter2'), 'en');

        self::assertSame(['type' => 'about:blank', 'title' => 'Internal Server Error', 'status' => 500, 'code' => 'internal_error', 'detail' => 'An unexpected error occurred.'], $body);
        $logs = $this->logger->cleanLogs();
        self::assertCount(1, $logs);
        self::assertSame('error', $logs[0][0]);
        self::assertStringContainsString('password=hunter2', $logs[0][1]);
    }

    public function testOtherRequestsAreLeftToTheDefaultErrorHandling(): void
    {
        foreach (['/time-tracking', '/api', '/api/docs', '/mcp', '/api/v10/me'] as $path) {
            $event = $this->event(new RuntimeException('boom'), Request::create($path));
            ($this->listener)($event);

            self::assertNull($event->getResponse(), $path);
        }
        self::assertSame([], $this->logger->cleanLogs());
    }

    /**
     * @return array<string,mixed>
     */
    private function render(Throwable $exception, string $locale): array
    {
        $response = $this->response($exception, $locale);
        self::assertSame('application/problem+json', $response->headers->get('Content-Type'));

        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($response->getStatusCode(), $body['status']);

        return $body;
    }

    private function response(Throwable $exception, string $locale): Response
    {
        $request = Request::create('/api/v1/time-entries', 'POST');
        $request->setLocale($locale);
        $stack = static::getContainer()->get(RequestStack::class);
        $stack->push($request);

        try {
            $event = $this->event($exception, $request);
            ($this->listener)($event);
        } finally {
            $stack->pop();
        }

        self::assertNotNull($event->getResponse());

        return $event->getResponse();
    }

    private function event(Throwable $exception, Request $request): ExceptionEvent
    {
        return new ExceptionEvent(static::$kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception);
    }
}
