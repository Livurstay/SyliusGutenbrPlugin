<?php

declare(strict_types=1);

namespace SyliusGutenbrPlugin\Client;

use SyliusGutenbrPlugin\Client\Exception\AuthenticationException;
use SyliusGutenbrPlugin\Client\Exception\GutenbrApiException;
use SyliusGutenbrPlugin\Client\Exception\NotFoundException;
use SyliusGutenbrPlugin\Client\Exception\RateLimitException;

interface GutenbrClientInterface
{
    public const DEFAULT_BASE_URI = 'https://app.gutenbr.fr';

    /**
     * Retourne le détail de l'identité de marque pour le client authentifié.
     *
     * @return array<array-key, mixed>
     *
     * @throws AuthenticationException
     * @throws GutenbrApiException
     */
    public function getBrandIdentity(): array;

    /**
     * Mise à jour de l'identité de marque (partielle ou complète).
     *
     * @param array<string, mixed> $data
     *
     * @return array<array-key, mixed>
     *
     * @throws AuthenticationException
     * @throws GutenbrApiException
     */
    public function updateBrandIdentity(array $data): array;

    /**
     * Liste des consommations de crédits.
     *
     * @param string|null $from Date de début (format YYYY-MM-DD)
     * @param string|null $to Date de fin (format YYYY-MM-DD)
     * @param int|null $page Numéro de la page
     *
     * @return array<array-key, mixed>
     *
     * @throws AuthenticationException
     * @throws GutenbrApiException
     */
    public function getConsumptions(?string $from = null, ?string $to = null, ?int $page = null): array;

    /**
     * Détails d'une consommation de crédits.
     *
     * @return array<array-key, mixed>
     *
     * @throws AuthenticationException
     * @throws NotFoundException
     * @throws GutenbrApiException
     */
    public function getConsumption(int $id): array;

    /**
     * Retourne le solde des crédits restants.
     *
     * @return array<array-key, mixed>
     *
     * @throws AuthenticationException
     * @throws GutenbrApiException
     */
    public function getBalance(): array;

    /**
     * Liste des langues disponibles.
     *
     * @return array<array-key, mixed>
     *
     * @throws AuthenticationException
     * @throws GutenbrApiException
     */
    public function getLanguages(): array;

    /**
     * Liste des commandes passées.
     *
     * @param string|null $from Date de début (format YYYY-MM-DD)
     * @param string|null $to Date de fin (format YYYY-MM-DD)
     * @param int|null $page Numéro de la page
     *
     * @return array<array-key, mixed>
     *
     * @throws AuthenticationException
     * @throws GutenbrApiException
     */
    public function getOrders(?string $from = null, ?string $to = null, ?int $page = null): array;

    /**
     * Détails d'une commande et de sa facture associée.
     *
     * @return array<array-key, mixed>
     *
     * @throws AuthenticationException
     * @throws NotFoundException
     * @throws GutenbrApiException
     */
    public function getOrder(string $number): array;

    /**
     * Liste des services de rédaction disponibles.
     *
     * @return array<array-key, mixed>
     *
     * @throws AuthenticationException
     * @throws GutenbrApiException
     */
    public function getServices(): array;

    /**
     * Détails d'un service de rédaction.
     *
     * @return array<array-key, mixed>
     *
     * @throws AuthenticationException
     * @throws NotFoundException
     * @throws GutenbrApiException
     */
    public function getService(string $code): array;

    /**
     * Exécution synchrone d'un service de rédaction.
     *
     * @param string $serviceCode Code du service (ex: DESC01)
     * @param array<string, mixed> $payload Contenu de la requête (ou directement les 'fields')
     * @param string|null $writer Code du rédacteur (optionnel)
     *
     * @return array<array-key, mixed>
     *
     * @throws AuthenticationException
     * @throws NotFoundException
     * @throws RateLimitException
     * @throws GutenbrApiException
     */
    public function generate(string $serviceCode, array $payload, ?string $writer = null): array;

    /**
     * Demande de rédaction asynchrone (retourne job_id pour webhook).
     *
     * @param string $serviceCode Code du service (ex: DESC01)
     * @param array<string, mixed> $payload Contenu de la requête (ou directement les 'fields')
     * @param string|null $writer Code du rédacteur (optionnel)
     *
     * @return array<array-key, mixed>
     *
     * @throws AuthenticationException
     * @throws NotFoundException
     * @throws RateLimitException
     * @throws GutenbrApiException
     */
    public function generateAsync(string $serviceCode, array $payload, ?string $writer = null): array;

    /**
     * Évaluation de la qualité d'une rédaction.
     *
     * @param string $serviceCode Code du service (ex: DESC01)
     * @param array<string, mixed> $payload Contenu de la requête (ou directement les 'fields')
     * @param string|null $writer Code du rédacteur (optionnel)
     *
     * @return array<array-key, mixed>
     *
     * @throws AuthenticationException
     * @throws NotFoundException
     * @throws RateLimitException
     * @throws GutenbrApiException
     */
    public function evaluateQuality(string $serviceCode, array $payload, ?string $writer = null): array;

    /**
     * Liste des rédacteurs disponibles.
     *
     * @return array<array-key, mixed>
     *
     * @throws AuthenticationException
     * @throws GutenbrApiException
     */
    public function getWriters(): array;

    /**
     * Détails d'un rédacteur.
     *
     * @return array<array-key, mixed>
     *
     * @throws AuthenticationException
     * @throws NotFoundException
     * @throws GutenbrApiException
     */
    public function getWriter(string $code): array;

    /**
     * Liste des rédactions effectuées.
     *
     * @param string|null $from Date de début (format YYYY-MM-DD)
     * @param string|null $to Date de fin (format YYYY-MM-DD)
     * @param int|null $page Numéro de la page
     *
     * @return array<array-key, mixed>
     *
     * @throws AuthenticationException
     * @throws GutenbrApiException
     */
    public function getWritings(?string $from = null, ?string $to = null, ?int $page = null): array;

    /**
     * Détails d'une rédaction effectuée.
     *
     * @return array<array-key, mixed>
     *
     * @throws AuthenticationException
     * @throws NotFoundException
     * @throws GutenbrApiException
     */
    public function getWriting(int $id): array;

    /**
     * Envoie une requête personnalisée à l'API Gutenbr.
     *
     * @param string $method Méthode HTTP (GET, POST, PATCH, etc.)
     * @param string $uri Chemin relatif ou URI
     * @param array<string, mixed> $options Options de requête (query, json, headers, etc.)
     *
     * @return array<array-key, mixed>
     *
     * @throws AuthenticationException
     * @throws NotFoundException
     * @throws RateLimitException
     * @throws GutenbrApiException
     */
    public function request(string $method, string $uri, array $options = []): array;
}
