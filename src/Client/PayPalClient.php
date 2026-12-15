<?php

/*
 * This file is part of the Sylius package.
 *
 * (c) Sylius Sp. z o.o.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Sylius\PayPalPlugin\Client;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Log\LoggerInterface;
use Sylius\Component\Channel\Context\ChannelContextInterface;
use Sylius\Component\Core\Model\ChannelInterface;
use Sylius\PayPalPlugin\Exception\PayPalApiTimeoutException;
use Sylius\PayPalPlugin\Exception\PayPalAuthorizationException;
use Sylius\PayPalPlugin\Provider\PayPalConfigurationProviderInterface;
use Sylius\PayPalPlugin\Provider\UuidProviderInterface;
use Symfony\Component\HttpFoundation\Response;

final class PayPalClient implements PayPalClientInterface
{
    /**
     * @deprecated the $payPalConfigurationProvider, $channelContext, $baseUrl and $requestTrialsLimit arguments are
     *             deprecated since Sylius/PayPalPlugin 2.2.1 and will be removed in Sylius/PayPalPlugin 3.0.
     */
    public function __construct(
        private readonly ClientInterface $client,
        private readonly LoggerInterface $logger,
        private readonly UuidProviderInterface $uuidProvider,
        private readonly PayPalConfigurationProviderInterface $payPalConfigurationProvider,
        private readonly ChannelContextInterface $channelContext,
        private readonly string $baseUrl,
        private int $requestTrialsLimit,
        private readonly RequestFactoryInterface $requestFactory,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly bool $loggingLevelIncreased = false,
    ) {
    }

    /** @deprecated since Sylius/PayPalPlugin 2.2 and will be removed in Sylius/PayPalPlugin 3.0. */
    public function authorize(string $clientId, string $clientSecret): array
    {
        $response = $this->doRequest(
            'POST',
            $this->baseUrl . 'v1/oauth2/token',
            [
                'auth' => [$clientId, $clientSecret],
                'form_params' => ['grant_type' => 'client_credentials'],
            ],
        );

        if (Response::HTTP_OK !== $response->getStatusCode()) {
            throw new PayPalAuthorizationException();
        }

        return (array) json_decode($response->getBody()->getContents(), true);
    }

    public function get(string $url, string $token): array
    {
        return $this->request('GET', $url, $token);
    }

    public function post(string $url, string $token, ?array $data = null, array $extraHeaders = []): array
    {
        $headers = array_merge($extraHeaders, ['PayPal-Request-Id' => $this->uuidProvider->provide()]);

        return $this->request('POST', $url, $token, $data, $headers);
    }

    public function patch(string $url, string $token, ?array $data = null): array
    {
        return $this->request('PATCH', $url, $token, $data);
    }

    private function request(string $method, string $url, string $token, ?array $data = null, array $extraHeaders = []): array
    {
        $headers = [
            'Authorization' => 'Bearer ' . $token,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];

        $partnerAttributionId = $this->partnerAttributionId();
        if (null !== $partnerAttributionId) {
            $headers['PayPal-Partner-Attribution-Id'] = $partnerAttributionId;
        }

        $options = ['headers' => array_merge($headers, $extraHeaders)];

        if ($data !== null) {
            $options['json'] = $data;
        }

        $fullUrl = $this->baseUrl . $url;

        try {
            $response = $this->doRequest($method, $fullUrl, $options);
            if ($this->loggingLevelIncreased) {
                $this->logger->debug(sprintf('%s request to "%s" called successfully', $method, $fullUrl));
            }
        } catch (RequestException $exception) {
            /** @var ResponseInterface $response */
            $response = $exception->getResponse();
        }

        $content = (array) json_decode($response->getBody()->getContents(), true);

        if (
            (!in_array($response->getStatusCode(), [Response::HTTP_OK, Response::HTTP_NO_CONTENT], true)) &&
            isset($content['debug_id'])
        ) {
            $this
                ->logger
                ->error(sprintf('%s request to "%s" failed with debug ID %s', $method, $fullUrl, (string) $content['debug_id']))
            ;
        }

        return $content;
    }

    private function partnerAttributionId(): ?string
    {
        try {
            /** @var ChannelInterface $channel */
            $channel = $this->channelContext->getChannel();

            return $this->payPalConfigurationProvider->getPartnerAttributionId($channel);
        } catch (\Throwable $exception) {
            $this->logger->warning(sprintf(
                'Could not resolve the PayPal partner attribution id: %s',
                $exception->getMessage(),
            ));

            return null;
        }
    }

    private function doRequest(string $method, string $fullUrl, array $options): ResponseInterface
    {
        try {
            $request = $this->requestFactory->createRequest($method, $fullUrl);

            if (isset($options['auth'])) {
                $request = $request->withHeader(
                    'Authorization',
                    sprintf(
                        'Basic %s',
                        base64_encode(sprintf('%s:%s', $options['auth'][0], $options['auth'][1])),
                    ),
                );
            }

            if (isset($options['form_params'])) {
                $request = $request->withHeader('Content-Type', 'application/x-www-form-urlencoded');
                $request = $request->withBody(
                    $this->streamFactory->createStream(
                        http_build_query(
                            $options['form_params'],
                            '',
                            '&',
                            \PHP_QUERY_RFC1738,
                        ),
                    ),
                );
            }

            if (isset($options['json'])) {
                $request = $request->withBody(
                    $this->streamFactory->createStream(json_encode($options['json'])),
                );
            }

            if (isset($options['headers'])) {
                foreach ($options['headers'] as $header => $headerValue) {
                    $request = $request->withHeader($header, $headerValue);
                }
            }

            $response = $this->client->sendRequest($request);
        } catch (ConnectException $exception) {
            --$this->requestTrialsLimit;
            if ($this->requestTrialsLimit === 0) {
                throw new PayPalApiTimeoutException();
            }

            return $this->doRequest($method, $fullUrl, $options);
        } catch (RequestException $exception) {
            /** @var ResponseInterface $response */
            $response = $exception->getResponse();
        }

        return $response;
    }
}
