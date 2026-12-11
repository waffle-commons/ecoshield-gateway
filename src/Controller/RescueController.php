<?php

declare(strict_types=1);

namespace App\Controller;

use App\Exception\GatewayException;
use App\Proxy\ProxyController;
use App\Shield\ResponseCache;
use PDO;
use PDOException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Waffle\Commons\Contracts\Config\ConfigInterface;
use Waffle\Commons\Contracts\Data\Connection\RelationalConnectionPoolInterface;
use Waffle\Commons\Contracts\Data\Exception\DatabaseExceptionInterface;
use Waffle\Commons\Contracts\Routing\Attribute\Route;
use Waffle\Commons\Contracts\Routing\Constant as Routing;
use Waffle\Commons\Contracts\Security\Attribute\PublicAccess;
use Waffle\Commons\Data\Exception\DatabaseException;
use Waffle\Core\BaseController;
use Waffle\Exception\RenderingException;

/**
 * Pilier 1 — **Interception (Rescue)**.
 *
 * Les routes servies ici ne passent jamais par le monolithe : pas de proxy, pas
 * de bootstrap de framework legacy — au plus une lecture en base, par le pool du
 * worker, et le Shield devant elle. C'est la moitié
 * « Strangler Fig » du POC — on reprend une route à la fois au monolithe, en
 * commençant par celles qui lui coûtent le plus cher, pendant que tout le reste
 * continue d'être proxyfié sans rien changer côté client.
 *
 * L'écart mesurable tient à ce qui n'a PAS lieu : en mode worker, le framework
 * est déjà en mémoire quand la requête arrive. Il n'y a pas d'autoload, pas de
 * relecture de configuration, pas de reconstruction de conteneur — le coût de
 * démarrage que PHP-FPM paie à chaque requête, celui que la page d'accueil
 * annonce diviser par cinq.
 *
 * Les deux routes de démonstration, `product()` et `user()`, sont **fermées par
 * défaut** : elles ne répondent que si l'exploitant les ouvre
 * (`ECOSHIELD_RESCUE`, que seuls le banc et le laboratoire posent). Fermées,
 * elles relaient la requête au monolithe exactement comme l'attrape-tout : la
 * configuration de production ne masque aucune route du legacy. Une reprise
 * réelle ajoute SES routes ici, sans ce drapeau.
 *
 * `#[PublicAccess]` : une passerelle d'infrastructure ne porte pas d'ABAC ; sans
 * cet opt-out explicite, le SecureContainer fail-closed répondrait 403.
 */
#[Route(path: '/', name: 'rescue_')]
final class RescueController extends BaseController
{
    /**
     * Sonde de vivacité. Répond sans toucher au legacy — c'est précisément ce
     * qui la rend utile : elle dit si LA PASSERELLE est vivante, pas si l'amont
     * l'est. Un orchestrateur qui redémarre la passerelle parce que le monolithe
     * est tombé ne fait qu'aggraver l'incident.
     *
     * @throws RenderingException
     */
    #[Route(path: '__ecoshield/health', methods: [Routing::METHOD_GET], name: 'health')]
    #[PublicAccess]
    public function health(): ResponseInterface
    {
        return $this->jsonResponse(data: [
            'status' => 'ok',
            'gateway' => 'ecoshield',
            'mode' => 'worker',
        ]);
    }

    /**
     * Route « secourue » de démonstration.
     *
     * Dans le scénario du POC, `/api/products/{id}` est un point chaud du
     * monolithe : lecture triviale, mais payée au prix fort parce que le
     * framework legacy redémarre pour la servir. EcoShield la sert nativement ;
     * le client ne voit aucune différence, sinon la latence.
     *
     * La charge utile est volontairement statique : ce qui est démontré ici est
     * le COÛT DU CHEMIN, pas la richesse du domaine. Une reprise réelle irait
     * chercher la donnée via `waffle-commons/data`.
     *
     * @throws RenderingException
     * @throws GatewayException Fermée, quand la requête ne peut pas être relayée.
     */
    #[Route(path: 'api/products/{id}', methods: [Routing::METHOD_GET], name: 'product')]
    #[PublicAccess]
    public function product(
        string $id,
        ServerRequestInterface $request,
        ConfigInterface $config,
        ProxyController $proxy,
        ResponseCache $shield,
    ): ResponseInterface {
        if (!self::enabled($config, 'gateway.rescue.enabled')) {
            return $this->relay($request, $proxy, $shield);
        }

        return $this->jsonResponse(data: [
            'id' => $id,
            'name' => 'Produit ' . $id,
            'served_by' => 'ecoshield-gateway',
            'note' => 'Route interceptée : servie depuis le worker, sans toucher au monolithe legacy.',
        ]);
    }

    /**
     * Route reprise qui sert de la VRAIE donnée.
     *
     * `product()` ci-dessus rend une charge utile statique et le dit : elle
     * mesure le coût du CHEMIN. Elle ne peut pas, à elle seule, soutenir une
     * comparaison avec un monolithe — un monolithe va chercher sa donnée, et
     * comparer « boot + I/O » à « pas de boot, pas d'I/O » ne mesure pas une
     * architecture, cela mesure la présence d'une requête SQL.
     *
     * Cette route-ci ferme l'écart : UNE lecture indexée, la même des deux côtés,
     * sur la même base et la même ligne. Ce qui reste alors dans le delta est ce
     * que le mode worker supprime réellement — le démarrage du framework — et
     * plus le fait qu'un camp interroge une base et l'autre non.
     *
     * La requête est paramétrée (marqueur `?`, jamais de concaténation), et la
     * connexion empruntée retourne au pool au reset de fin de requête.
     *
     * Un identifiant inconnu répond `200 {found: false}` et NON 404 : le banc
     * compare des percentiles de latence, et mélanger deux statuts mélangerait
     * deux distributions. C'est le même choix que la démo de lecture du squelette.
     *
     * Le Shield sert aussi cette route (`gateway.rescue.cache`) : un hit ne
     * touche pas la base, et les mêmes refus s'appliquent qu'aux réponses du
     * monolithe — rien derrière un `Authorization` ou un `Cookie`, rien d'autre
     * qu'un 200. Le banc le coupe, pour que la lecture comparée reste la même
     * requête des deux côtés.
     *
     * @throws RenderingException
     * @throws GatewayException Fermée, quand la requête ne peut pas être relayée.
     * @throws DatabaseExceptionInterface|PDOException Quand la base refuse la requête (SQLSTATE de
     *         classe 42) : un défaut du déploiement, qu'ErrorHandlerMiddleware rend en 500.
     */
    #[Route(path: 'api/users/{id}', methods: [Routing::METHOD_GET], name: 'user')]
    #[PublicAccess]
    public function user(
        string $id,
        ServerRequestInterface $request,
        RelationalConnectionPoolInterface $pool,
        ResponseCache $shield,
        ConfigInterface $config,
        ProxyController $proxy,
        LoggerInterface $logger,
    ): ResponseInterface {
        if (!self::enabled($config, 'gateway.rescue.enabled')) {
            return $this->relay($request, $proxy, $shield);
        }

        $shielded = $config->getBool('gateway.rescue.cache') !== false;
        if ($shielded) {
            $cached = $shield->lookup($request, $this->responseFactory->createResponse());
            if ($cached instanceof ResponseInterface) {
                return $cached;
            }
        }

        try {
            $pdo = $pool->acquire()->pdo();
            $statement = $pdo->prepare('SELECT id, email, created_at FROM users WHERE id = ?');

            $user = null;
            if ($statement !== false && $statement->execute([$id])) {
                // `PDOStatement::fetch()` est typé `mixed` : la frontière avec le
                // pilote est l'un des rares endroits où le `mixed` est inhérent
                // plutôt que subi. Il est annoté ICI, au plus près, et prouvé par
                // le `is_array()` juste en dessous — plutôt que propagé plus loin.
                /** @var array<string, scalar|null>|false $row */
                $row = $statement->fetch(PDO::FETCH_ASSOC);
                if (is_array($row)) {
                    $user = $row;
                }
            }
        } catch (DatabaseExceptionInterface|PDOException $unavailable) {
            // GW-13 : une requête que la base refuse (SQLSTATE de classe 42 : la
            // syntaxe, une table ou une colonne absente, les droits) ne dit rien
            // de sa disponibilité. C'est un défaut du déploiement : il remonte à
            // ErrorHandlerMiddleware, rendu en 500 et journalisé avec sa trace.
            if (self::isRefusedQuery($unavailable)) {
                throw $unavailable;
            }

            // Aucune base configurée, injoignable, ou une autre erreur du pilote. 503
            // plutôt qu'une trace : la passerelle reste parfaitement capable de
            // proxyfier et de servir son cache, et seule CETTE route est privée de
            // sa source. C'est ce qui permet à la démonstration par défaut de
            // tourner sans PostgreSQL. Le client n'en apprend rien ; le journal,
            // si. Tout le reste est un bogue, et remonte à ErrorHandlerMiddleware.
            $logger->warning('Rescued route database unavailable; answering 503.', [
                'exception' => $unavailable,
            ]);

            return $this->jsonResponse(data: [
                'error' => 'database_unavailable',
                'detail' => 'Aucune source de données joignable pour cette route reprise.',
            ], status: 503);
        }

        $response = $this->jsonResponse(data: [
            'found' => $user !== null,
            'user' => $user,
            'served_by' => 'ecoshield-gateway',
        ]);

        return $shielded ? $shield->store($request, $response) : $response;
    }

    /**
     * Une requête que la base refuse : un SQLSTATE de classe 42 (« syntax error or
     * access rule violation »), 42P01 — la table absente — compris. Le pool le porte
     * déjà ; d'une exception du pilote, DatabaseException le lit dans `errorInfo`.
     */
    private static function isRefusedQuery(DatabaseExceptionInterface|PDOException $failure): bool
    {
        $sqlState = $failure instanceof DatabaseExceptionInterface
            ? $failure->getSqlState()
            : DatabaseException::fromThrowable($failure)->getSqlState();

        return $sqlState !== null && str_starts_with($sqlState, '42');
    }

    /**
     * Sonde de diagnostic mémoire — le relevé vu du worker.
     *
     * `docker stats` mesure le RSS du CONTENEUR : il englobe Caddy, le runtime
     * Go, l'opcache et les arènes que l'allocateur n'a pas encore rendues au
     * noyau. C'est la vérité de l'exploitant, et c'est le chiffre publié par
     * `bench/BENCH-RESULT.md` — mais il est trop grossier pour trancher une
     * dérive de quelques centaines de kio. Cette route rend le chiffre que seul
     * PHP connaît : le tas du worker qui sert la requête.
     *
     * Les deux résolutions sont publiées parce qu'elles ne disent pas la même
     * chose, et que confondre les deux est l'erreur classique :
     *
     *  - `heap_bytes` (`memory_get_usage(false)`) — les octets réellement
     *    détenus par le tas PHP, à l'octet près. C'est la SEULE résolution
     *    capable de voir une dérive de l'ordre de 256 kio.
     *  - `heap_real_bytes` (`memory_get_usage(true)`) — les blocs réclamés à
     *    l'OS, qui bougent par paliers de 2 Mio. Un palier franchi en cours de
     *    soak dit que l'allocateur a dû s'agrandir : c'est un signal binaire,
     *    pas une mesure fine, et l'utiliser pour juger un seuil en kio ne
     *    mesurerait que la granularité de l'allocateur.
     *
     * Les `peak_*` sont monotones par thread : elles ne redescendent jamais et
     * donnent donc la ligne de plus haute eau depuis le démarrage du worker.
     *
     * En mode worker FrankenPHP, chaque worker porte SON PROPRE tas (PHP est
     * compilé en ZTS, l'allocateur est par thread) : deux relevés consécutifs
     * peuvent venir de deux workers différents. Un relevé isolé ne veut donc
     * rien dire, et l'analyse ne travaille que sur l'enveloppe — voir
     * `bench/scripts/perf-report.py`.
     *
     * Rien n'est compté, rien n'est mémorisé entre deux requêtes : un compteur
     * d'itérations serait exactement l'état que le soak cherche à prouver
     * absent, et il ferait tomber `wfl igor` sur le contrôleur qui l'héberge.
     *
     * La route est **fermée par défaut** : publier en permanence l'empreinte
     * mémoire d'une passerelle exposée renseigne un attaquant sur l'effet de ses
     * requêtes. `ECOSHIELD_DIAGNOSTICS=1` l'ouvre, et seul le banc le fait.
     *
     * @throws RenderingException
     */
    #[Route(path: '__ecoshield/memory', methods: [Routing::METHOD_GET], name: 'memory')]
    #[PublicAccess]
    public function memory(ConfigInterface $config): ResponseInterface
    {
        if (!self::enabled($config, 'gateway.diagnostics')) {
            return $this->jsonResponse(data: [
                'error' => 'not_found',
                'detail' => 'La sonde de diagnostic est fermée (ECOSHIELD_DIAGNOSTICS).',
            ], status: 404);
        }

        return $this->jsonResponse(data: [
            'heap_bytes' => memory_get_usage(),
            'heap_real_bytes' => memory_get_usage(real_usage: true),
            'peak_bytes' => memory_get_peak_usage(),
            'peak_real_bytes' => memory_get_peak_usage(real_usage: true),
        ]);
    }

    /**
     * Un drapeau d'exploitation lu depuis l'environnement.
     *
     * `%env(...)%` rend une CHAÎNE, ou `null` quand la variable n'est pas
     * définie : `getBool()` lèverait sur "1" plutôt que de le lire. La lecture
     * suit donc celle de `public/index.php` pour `APP_DEBUG`, et l'absence vaut
     * fermeture.
     */
    private static function enabled(ConfigInterface $config, string $key): bool
    {
        $flag = $config->getString($key);

        return $flag !== null && filter_var($flag, FILTER_VALIDATE_BOOL);
    }

    /**
     * Le chemin de l'attrape-tout ({@see GatewayController::proxy()}) : le
     * Shield d'abord, puis le monolithe.
     *
     * @throws GatewayException Quand le message entrant est impossible à relayer
     *                          sans risque, ou que l'amont est injoignable.
     */
    private function relay(
        ServerRequestInterface $request,
        ProxyController $proxy,
        ResponseCache $shield,
    ): ResponseInterface {
        $cached = $shield->lookup($request, $this->responseFactory->createResponse());
        if ($cached instanceof ResponseInterface) {
            return $cached;
        }

        return $shield->store($request, $proxy->proxy($request));
    }
}
