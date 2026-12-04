<?php

declare(strict_types=1);

namespace App\Shield;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Une réponse telle que le Shield la conserve : statut, en-têtes et corps.
 *
 * C'est la frontière de désérialisation du Shield, et le seul endroit où une
 * valeur lue du cache est vérifiée : tant qu'elle n'a pas été prouvée, elle n'a
 * pas de type (format changé, backend partagé avec un autre service). Une entrée
 * mal formée se solde par un miss, jamais par une réponse à moitié reconstruite.
 */
final readonly class CachedEntry
{
    /**
     * @param array<array-key, list<string>> $headers
     */
    private function __construct(
        private int $status,
        private array $headers,
        private string $body,
    ) {}

    /** L'entrée à conserver pour cette réponse, dont le corps a déjà été lu. */
    public static function of(ResponseInterface $response, string $body): self
    {
        $headers = [];
        foreach ($response->getHeaders() as $name => $values) {
            $headers[$name] = array_values($values);
        }

        return new self($response->getStatusCode(), $headers, $body);
    }

    /**
     * L'entrée que décrit une valeur lue du cache, ou `null` quand elle n'en a pas
     * la forme. Chaque champ est vérifié sur place, sans variable intermédiaire.
     */
    public static function fromArray(array $stored): ?self
    {
        if (
            !is_int($stored['status'] ?? null)
            || !is_array($stored['headers'] ?? null)
            || !is_string($stored['body'] ?? null)
        ) {
            return null;
        }

        $headers = [];
        foreach (array_filter($stored['headers'], is_array(...)) as $name => $values) {
            // Les valeurs sont filtrées, pas castées : une entrée corrompue doit
            // perdre l'en-tête douteux, jamais fabriquer une chaîne à partir de
            // n'importe quoi et la renvoyer au client comme si l'amont l'avait émise.
            $strings = array_values(array_filter($values, is_string(...)));
            if ($strings === []) {
                continue;
            }

            $headers[$name] = $strings;
        }

        return new self($stored['status'], $headers, $stored['body']);
    }

    /**
     * La forme sous laquelle le cache conserve l'entrée.
     *
     * @return array{status: int, headers: array<array-key, list<string>>, body: string}
     */
    public function toArray(): array
    {
        return ['status' => $this->status, 'headers' => $this->headers, 'body' => $this->body];
    }

    /** La réponse rejouée : `$template` porte le statut, les en-têtes et un flux neuf du corps. */
    public function toResponse(ResponseInterface $template, StreamFactoryInterface $streams): ResponseInterface
    {
        $response = $template->withStatus($this->status)->withBody($streams->createStream($this->body));

        foreach ($this->headers as $name => $values) {
            $response = $response->withHeader((string) $name, $values);
        }

        return $response;
    }
}
