<?php

/**
 * @package     WebEau.Plugin
 * @subpackage  Task.LinkChecker
 *
 * @copyright   (C) 2026 web-eau.net
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace WebEau\Plugin\Task\LinkChecker\Extension;

use Joomla\CMS\Access\Access;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent;
use Joomla\Component\Scheduler\Administrator\Task\Status as TaskStatus;
use Joomla\Component\Scheduler\Administrator\Traits\TaskPluginTrait;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Event\SubscriberInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Vérifie les liens A, B et C (onglet « Images et liens ») des articles publiés
 * et prévient par messagerie privée Joomla quand un lien change d'état.
 */
final class LinkChecker extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;
    use TaskPluginTrait;

    protected const TASKS_MAP = [
        'plg_task_linkchecker_check' => [
            'langConstPrefix' => 'PLG_TASK_LINKCHECKER_CHECK',
            'form'            => 'linkchecker',
            'method'          => 'checkLinks',
        ],
    ];

    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onTaskOptionsList'    => 'advertiseRoutines',
            'onExecuteTask'        => 'standardRoutineHandler',
            'onContentPrepareForm' => 'enhanceTaskItemForm',
        ];
    }

    /**
     * Routine principale.
     */
    protected function checkLinks(ExecuteTaskEvent $event): int
    {
        $params = $event->getArgument('params');
        $lang   = $this->getApplication()->getLanguage();
        $db     = $this->getDatabase();

        $links          = $params->links ?? ['b', 'c'];
        $links          = array_values(array_intersect(\is_array($links) ? $links : explode(',', (string) $links), ['a', 'b', 'c']));
        $batchSize      = max(1, (int) ($params->batch_size ?? 50));
        $minAgeDays     = max(0, (int) ($params->min_age_days ?? 0));
        $maxRuntime     = max(10, (int) ($params->max_runtime ?? 45));
        $timeout        = max(2, (int) ($params->timeout ?? 20));
        $confirmCount   = max(1, (int) ($params->confirm_count ?? 3));
        $notifyRedirect = (bool) ($params->notify_redirects ?? 1);
        $notifyRecovery = (bool) ($params->notify_recovery ?? 1);
        $notifyGroup    = (int) ($params->notify_group ?? 8);
        $userAgent      = (string) ($params->user_agent ?? 'Mozilla/5.0');
        $tolerated      = array_map('intval', array_filter(array_map('trim', explode(',', (string) ($params->tolerated_codes ?? '')))));
        $shorteners     = array_filter(array_map(
            static function ($d) {
                return strtolower(trim($d));
            },
            explode(',', (string) ($params->affiliate_domains ?? ''))
        ));
        $options        = [
            'blocking_hosts'     => array_values(array_filter(array_map(
                static function ($d) {
                    return strtolower(trim(preg_replace('#^https?://#i', '', trim($d)), '/ '));
                },
                explode(',', (string) ($params->blocking_hosts ?? ''))
            ))),
            'builtin_affiliates' => (bool) ($params->builtin_affiliates ?? 1),
            'ignore_language'    => (bool) ($params->ignore_language_redirects ?? 1),
            'retry'              => (bool) ($params->retry ?? 1),
        ];
        $hostDelay      = max(0, min(10, (float) ($params->host_delay ?? 1)));
        $lastHost       = '';
        $lastTime       = 0.0;

        if (!\function_exists('curl_init')) {
            $this->logTask($lang->_('PLG_TASK_LINKCHECKER_LOG_NO_CURL'), 'error');

            return TaskStatus::KNOCKOUT;
        }

        if (!$links) {
            $this->logTask($lang->_('PLG_TASK_LINKCHECKER_LOG_NO_FIELDS'), 'warning');

            return TaskStatus::OK;
        }

        // Numéro stocké dans field_id : 1 = lien A, 2 = lien B, 3 = lien C
        $linkIds = ['a' => 1, 'b' => 2, 'c' => 3];
        $labels  = [1 => 'Link A', 2 => 'Link B', 3 => 'Link C'];

        // 1. Nettoyage : statuts des fiches supprimées ou dépubliées
        $this->purgeOrphans();

        // 2. Liens A/B/C (onglet « Images et liens ») des articles publiés
        $query = $this->newQuery()
            ->select($db->quoteName(['id', 'title', 'urls']))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('state') . ' = 1')
            ->where($db->quoteName('urls') . ' <> ' . $db->quote(''));

        $articles = $db->setQuery($query)->loadObjectList();

        // 3. Statuts déjà connus
        $query = $this->newQuery()
            ->select($db->quoteName(['id', 'item_id', 'field_id', 'url', 'notified_status', 'pending_count', 'last_check']))
            ->from($db->quoteName('#__linkchecker_status'));

        $known = [];

        foreach ($db->setQuery($query)->loadObjectList() as $st) {
            $known[$st->item_id . ':' . $st->field_id] = $st;
        }

        $candidates = [];
        $threshold  = $minAgeDays ? Factory::getDate('-' . $minAgeDays . ' days')->toSql() : null;

        foreach ($articles as $article) {
            $urls = json_decode((string) $article->urls, true);

            if (!\is_array($urls)) {
                continue;
            }

            foreach ($links as $letter) {
                $url = trim((string) ($urls['url' . $letter] ?? ''));

                if ($url === '') {
                    continue;
                }

                $fieldId = $linkIds[$letter];
                $st      = $known[$article->id . ':' . $fieldId] ?? null;

                // Lien vérifié récemment, sans changement en attente et dont l'URL n'a pas changé : on le saute
                if (
                    $threshold && $st && $st->last_check
                    && (int) $st->pending_count === 0
                    && (string) $st->url === $url
                    && (string) $st->last_check > $threshold
                ) {
                    continue;
                }

                $candidates[] = (object) [
                    'item_id'         => (int) $article->id,
                    'title'           => (string) $article->title,
                    'field_id'        => $fieldId,
                    'url'             => $url,
                    'status_id'       => $st ? (int) $st->id : 0,
                    'old_url'         => $st ? (string) $st->url : '',
                    'notified_status' => $st ? (string) $st->notified_status : 'ok',
                    'pending_count'   => $st ? (int) $st->pending_count : 0,
                    'last_check'      => $st && $st->last_check ? (string) $st->last_check : '1970-01-01 00:00:00',
                ];
            }
        }

        // D'abord les changements en attente de confirmation, puis les liens jamais vérifiés, puis les plus anciens
        usort($candidates, static function ($x, $y) {
            $px = $x->pending_count > 0 ? 0 : 1;
            $py = $y->pending_count > 0 ? 0 : 1;

            return $px <=> $py ?: strcmp($x->last_check, $y->last_check);
        });

        $rows = \array_slice($candidates, 0, $batchSize);

        $start   = microtime(true);
        $checked = 0;
        $changes = [];
        $now     = Factory::getDate()->toSql();

        foreach ($rows as $row) {
            if ((microtime(true) - $start) > $maxRuntime) {
                break;
            }

            $url = trim((string) $row->url);

            // URL modifiée dans la fiche : on repart de zéro
            if ($row->status_id && $row->old_url !== $url) {
                $row->notified_status = 'ok';
                $row->pending_count   = 0;
            }

            $notified = $row->status_id ? (string) $row->notified_status : 'ok';
            $pending  = $row->status_id ? (int) $row->pending_count : 0;

            // Petite pause entre deux liens du même site, pour ne pas déclencher ses protections anti-robots
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));

            if ($hostDelay > 0 && $host === $lastHost) {
                $wait = $hostDelay - (microtime(true) - $lastTime);

                if ($wait > 0) {
                    usleep((int) ($wait * 1000000));
                }
            }

            // Une nouvelle tentative n'est faite que s'il reste assez de temps
            $options['deadline'] = $start + $maxRuntime;

            $result = $this->probe($url, $timeout, $userAgent, $tolerated, $shorteners, $options);
            $checked++;

            $lastHost = $host;
            $lastTime = microtime(true);

            $state = $result['status'];

            if ($state === 'redirect' && !$notifyRedirect) {
                $state = 'ok';
            }

            $lastChange = null;

            if ($state === $notified) {
                $pending = 0;
            } else {
                $pending++;

                if ($pending >= $confirmCount) {
                    // Changement d'état confirmé
                    if ($state !== 'ok' || $notifyRecovery) {
                        $changes[] = [
                            'item_id'  => (int) $row->item_id,
                            'title'    => (string) $row->title,
                            'field'    => $labels[$row->field_id],
                            'url'      => $url,
                            'old'      => $notified,
                            'new'      => $state,
                            'code'     => $result['code'],
                            'redirect' => $result['redirect'],
                            'message'  => $result['message'],
                        ];
                    }

                    $this->addLog((int) $row->item_id, (int) $row->field_id, $url, $notified, $state, $result, $now);

                    $notified   = $state;
                    $pending    = 0;
                    $lastChange = $now;
                }
            }

            $record = (object) [
                'item_id'         => (int) $row->item_id,
                'field_id'        => (int) $row->field_id,
                'url'             => mb_substr($url, 0, 2048),
                'status'          => $result['status'],
                'http_code'       => $result['code'],
                'redirect_url'    => mb_substr($result['redirect'], 0, 2048),
                'message'         => mb_substr($result['message'], 0, 255),
                'pending_count'   => min($pending, 255),
                'notified_status' => $notified,
                'last_check'      => $now,
            ];

            if ($lastChange) {
                $record->last_change = $lastChange;
            }

            if ($row->status_id) {
                $record->id = (int) $row->status_id;
                $db->updateObject('#__linkchecker_status', $record, 'id');
            } else {
                $db->insertObject('#__linkchecker_status', $record);
            }
        }

        if ($changes) {
            $this->notify($changes, $notifyGroup);
        }

        $summary = \sprintf($lang->_('PLG_TASK_LINKCHECKER_LOG_SUMMARY'), $checked, \count($changes));
        $this->logTask($summary);
        $this->snapshot['output'] = $summary;

        return TaskStatus::OK;
    }

    /**
     * Teste une URL en suivant les redirections une par une (10 au maximum).
     *
     * Erreur : la destination finale ne répond pas ou renvoie un code 4xx/5xx non toléré.
     * Redirection signalée :
     *  - la destination finale est une page d'accueil alors que le lien visait une page précise
     *    (produit retiré redirigé vers l'accueil) ;
     *  - ou le premier saut est permanent (301/308) vers une autre adresse, sauf pour les
     *    domaines de liens courts d'affiliation, qui redirigent par nature.
     *
     * Pas de réponse (délai dépassé, connexion coupée…) : une seconde tentative est faite
     * après une courte pause avant de conclure à une erreur.
     *
     * @return array{status:string, code:int, redirect:string, message:string}
     */
    private function probe(string $url, int $timeout, string $userAgent, array $tolerated, array $shorteners, array $options = []): array
    {
        if (!preg_match('#^https?://#i', $url)) {
            return ['status' => 'error', 'code' => 0, 'redirect' => '', 'message' => 'Invalid URL'];
        }

        $result = $this->probeOnce($url, $timeout, $userAgent, $tolerated, $shorteners, $options);

        $deadline = (float) ($options['deadline'] ?? 0);
        $enough   = !$deadline || (microtime(true) + 2 + $timeout) < $deadline;

        if ($result['status'] === 'error' && $result['code'] === 0 && !empty($options['retry']) && $enough) {
            sleep(2);
            $result = $this->probeOnce($url, $timeout, $userAgent, $tolerated, $shorteners, $options);
        }

        // Site déclaré comme bloquant les robots : une connexion coupée ou sans réponse n'est pas signalée
        // (les vraies réponses HTTP, 404 ou 500 par exemple, restent signalées)
        if ($result['status'] === 'error' && $result['code'] === 0 && $this->isBlockingHost($url, $options['blocking_hosts'] ?? [])) {
            return ['status' => 'ok', 'code' => 0, 'redirect' => '', 'message' => ''];
        }

        return $result;
    }

    private function probeOnce(string $url, int $timeout, string $userAgent, array $tolerated, array $shorteners, array $options): array
    {

        $current   = $url;
        $firstCode = 0;
        $hops      = 0;

        while (true) {
            // HEAD d'abord, GET si le serveur refuse HEAD ou répond une erreur
            // Délai court pour HEAD : certains serveurs ne répondent qu'aux requêtes GET
            $hop = $this->request($current, min($timeout, 10), $userAgent, true);

            if ($hop['code'] === 0 || $hop['code'] >= 400) {
                $hop = $this->request($current, $timeout, $userAgent, false);
            }

            if ($hops === 0) {
                $firstCode = $hop['code'];
            }

            if ($hop['code'] >= 300 && $hop['code'] < 400 && $hop['code'] !== 304 && $hop['redirect'] !== '') {
                if (++$hops > 10) {
                    return ['status' => 'error', 'code' => $hop['code'], 'redirect' => $current, 'message' => 'Too many redirects'];
                }

                $current = $hop['redirect'];

                continue;
            }

            break;
        }

        $code     = $hop['code'];
        $final    = $hops ? $current : '';
        $base     = ['code' => $code, 'redirect' => $final, 'message' => $hop['message']];

        if ($code === 0 || ($code >= 300 && $code < 400 && $code !== 304)) {
            return ['status' => 'error'] + $base;
        }

        if ($code >= 400 && !\in_array($code, $tolerated, true)) {
            return ['status' => 'error'] + $base;
        }

        if ($hops) {
            $origPath  = trim((string) parse_url($url, PHP_URL_PATH), '/');
            $finalPath = trim((string) parse_url($final, PHP_URL_PATH), '/');
            $affiliate = $this->isShortener($url, $shorteners)
                || (!empty($options['builtin_affiliates']) && $this->isAffiliate($url));

            // Produit retiré renvoyé vers la page d'accueil
            if ($finalPath === '' && ($origPath !== '' || $affiliate)) {
                return ['status' => 'redirect', 'code' => $firstCode] + $base;
            }

            // Redirection permanente d'un lien direct
            if (
                \in_array($firstCode, [301, 308], true)
                && !$affiliate
                && $this->normalise($url) !== $this->normalise($final)
                && !(!empty($options['ignore_language']) && $this->isLanguageRedirect($url, $final))
            ) {
                return ['status' => 'redirect', 'code' => $firstCode] + $base;
            }
        }

        return ['status' => 'ok'] + $base;
    }

    /**
     * Lien d'affiliation qui redirige par nature : l'entrée du réglage peut être un domaine
     * (1.envato.market) ou un début d'adresse (www.hotjoomlatemplates.com/affiliate/).
     */
    /**
     * Site déclaré dans le réglage « Sites qui bloquent les robots » (domaine, sous-domaines compris).
     */
    private function isBlockingHost(string $url, array $entries): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        foreach ($entries as $entry) {
            $entry = preg_replace('#/.*$#', '', $entry);

            if ($entry !== '' && ($host === $entry || substr($host, -\strlen('.' . $entry)) === '.' . $entry)) {
                return true;
            }
        }

        return false;
    }

    private function isShortener(string $url, array $entries): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $bare = strtolower(preg_replace('#^https?://#i', '', $url));

        foreach ($entries as $entry) {
            $entry = preg_replace('#^https?://#i', '', $entry);

            if ($entry === '') {
                continue;
            }

            if (strpos($entry, '/') === false ? $host === $entry : strpos($bare, $entry) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Liens d'affiliation courants, reconnus sans réglage : plateformes d'affiliation
     * (iDevAffiliate, Envato, ShareASale…) et paramètres de suivi dans l'adresse (aff=, ref=…).
     */
    private function isAffiliate(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = strtolower((string) parse_url($url, PHP_URL_PATH));

        $hosts = ['1.envato.market', 'shareasale.com', 'www.shareasale.com', 'click.linksynergy.com', 'www.anrdoezrs.net', 'www.dpbolvw.net', 'www.jdoqocy.com', 'www.kqzyfj.com', 'www.tkqlhce.com'];

        if (\in_array($host, $hosts, true) || preg_match('#(^|\.)idevaffiliate\.com$#', $host)) {
            return true;
        }

        if (preg_match('#/(idevaffiliate\.php|affiliates?/)#', $path)) {
            return true;
        }

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        foreach (array_keys($query) as $key) {
            if (\in_array(strtolower((string) $key), ['aff', 'affid', 'aff_id', 'affiliate', 'ref', 'idev_id', 'a_aid', 'partner'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Redirection qui ajoute seulement un code de langue ou index.php à la même adresse,
     * comme Joomla le fait souvent : /demo/ vers /demo/en/ ou /demo/index.php/en/.
     */
    private function isLanguageRedirect(string $url, string $final): bool
    {
        $a = parse_url($url);
        $b = parse_url($final);

        if (preg_replace('#^www\.#', '', strtolower($a['host'] ?? '')) !== preg_replace('#^www\.#', '', strtolower($b['host'] ?? ''))) {
            return false;
        }

        $from = rtrim($a['path'] ?? '', '/');
        $to   = rtrim($b['path'] ?? '', '/');

        // /index.php ajouté ou retiré seul
        $from = preg_replace('#/index\.php$#i', '', $from);

        if (strpos($to, $from) !== 0) {
            return false;
        }

        $rest = substr($to, \strlen($from));

        return (bool) preg_match('#^(/index\.php)?(/[a-z]{2}(-[a-z]{2})?)?$#i', $rest);
    }

    /**
     * Ignore les différences sans importance : http/https, www, barre finale.
     */
    private function normalise(string $url): string
    {
        $parts = parse_url($url);
        $host  = preg_replace('#^www\.#', '', strtolower($parts['host'] ?? ''));
        $path  = rtrim($parts['path'] ?? '', '/');
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';

        return $host . $path . $query;
    }

    private function request(string $url, int $timeout, string $userAgent, bool $head): array
    {
        $received = 0;
        $ch       = curl_init($url);

        curl_setopt_array($ch, [
            CURLOPT_NOBODY         => $head,
            CURLOPT_HTTPGET        => !$head,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => min($timeout, 10),
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_USERAGENT      => $userAgent,
            CURLOPT_ENCODING       => '',
            CURLOPT_SSL_VERIFYPEER => true,
            // HTTP/1.1 : certains serveurs coupent les flux HTTP/2 des robots (« stream reset »)
            CURLOPT_HTTP_VERSION   => CURL_HTTP_VERSION_1_1,
            CURLOPT_HTTPHEADER     => [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language: fr-FR,fr;q=0.9,en;q=0.8',
            ],
            // On n'a pas besoin du contenu : on coupe après 64 Ko
            CURLOPT_WRITEFUNCTION  => static function ($ch, string $data) use (&$received): int {
                $received += \strlen($data);

                return $received > 65536 ? 0 : \strlen($data);
            },
        ]);

        curl_exec($ch);

        $errno    = curl_errno($ch);
        $error    = curl_error($ch);
        $code     = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $redirect = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);

        unset($ch);

        // Erreur 23 = transfert interrompu volontairement par notre WRITEFUNCTION
        // Erreurs 18 et 56 avec un code HTTP : le serveur a répondu, puis a coupé la connexion sans la fermer
        // proprement (OpenSSL 3 : « unexpected eof while reading »). Sa réponse compte.
        if ($errno && $errno !== 23 && !($code > 0 && \in_array($errno, [18, 56], true))) {
            return ['code' => 0, 'redirect' => '', 'message' => mb_substr($error, 0, 255)];
        }

        return ['code' => $code, 'redirect' => $redirect, 'message' => ''];
    }

    private function addLog(int $itemId, int $fieldId, string $url, string $old, string $new, array $result, string $now): void
    {
        $log = (object) [
            'item_id'      => $itemId,
            'field_id'     => $fieldId,
            'url'          => mb_substr($url, 0, 2048),
            'old_status'   => $old,
            'new_status'   => $new,
            'http_code'    => $result['code'],
            'redirect_url' => mb_substr($result['redirect'], 0, 2048),
            'message'      => mb_substr($result['message'], 0, 255),
            'created'      => $now,
        ];

        $this->getDatabase()->insertObject('#__linkchecker_log', $log);
    }

    private function purgeOrphans(): void
    {
        $db = $this->getDatabase();

        $sql = 'DELETE ' . $db->quoteName('s') . ' FROM ' . $db->quoteName('#__linkchecker_status', 's')
            . ' LEFT JOIN ' . $db->quoteName('#__content', 'c') . ' ON ' . $db->quoteName('c.id') . ' = ' . $db->quoteName('s.item_id')
            . ' WHERE ' . $db->quoteName('c.id') . ' IS NULL OR ' . $db->quoteName('c.state') . ' <> 1';

        try {
            $db->setQuery($sql)->execute();
        } catch (\RuntimeException $e) {
            $this->logTask($e->getMessage(), 'warning');
        }
    }

    /**
     * Envoie un message privé récapitulatif à chaque membre du groupe choisi.
     */
    private function notify(array $changes, int $groupId): void
    {
        $lang  = $this->getApplication()->getLanguage();
        $lang->load('plg_task_linkchecker', JPATH_ADMINISTRATOR);

        $items = [];

        foreach ($changes as $c) {
            switch ($c['new']) {
                case 'redirect':
                    $state = \sprintf(
                        $lang->_('PLG_TASK_LINKCHECKER_STATE_REDIRECT'),
                        $c['code'],
                        htmlspecialchars($c['redirect'], ENT_QUOTES, 'UTF-8')
                    );
                    break;
                case 'error':
                    $state = \sprintf(
                        $lang->_('PLG_TASK_LINKCHECKER_STATE_ERROR'),
                        $c['code'] ?: htmlspecialchars($c['message'], ENT_QUOTES, 'UTF-8')
                    );
                    break;
                default:
                    $state = $lang->_('PLG_TASK_LINKCHECKER_STATE_OK');
            }

            $url  = htmlspecialchars($c['url'], ENT_QUOTES, 'UTF-8');
            $edit = $this->editLink($c['item_id']);

            $items[] = '<li><strong>' . htmlspecialchars($c['title'], ENT_QUOTES, 'UTF-8') . '</strong>'
                . ' (ID ' . $c['item_id'] . ', ' . htmlspecialchars($c['field'], ENT_QUOTES, 'UTF-8') . ')<br>'
                . '<a href="' . $url . '">' . $url . '</a><br>'
                . $state . ' – <a href="' . $edit . '">' . $lang->_('PLG_TASK_LINKCHECKER_EDIT') . '</a></li>';
        }

        $subject = \sprintf($lang->_('PLG_TASK_LINKCHECKER_SUBJECT'), \count($changes));
        $message = '<p>' . $lang->_('PLG_TASK_LINKCHECKER_INTRO') . '</p><ul>' . implode('', $items) . '</ul>';

        $userIds = $this->getRecipients($groupId);

        if (!$userIds) {
            $this->logTask($lang->_('PLG_TASK_LINKCHECKER_LOG_NO_RECIPIENT'), 'warning');

            return;
        }

        try {
            $model = $this->getApplication()->bootComponent('com_messages')
                ->getMVCFactory()->createModel('Message', 'Administrator', ['ignore_request' => true]);
        } catch (\Throwable $e) {
            $model = null;
        }

        foreach ($userIds as $userId) {
            $data = [
                'user_id_from' => $userId,
                'user_id_to'   => $userId,
                'subject'      => $subject,
                'message'      => $message,
                'date_time'    => Factory::getDate()->toSql(),
            ];

            $sent = false;

            try {
                $sent = $model && $model->save($data);
            } catch (\Throwable $e) {
                $sent = false;
            }

            // Repli : insertion directe (sans e-mail) si le modèle refuse
            if (!$sent) {
                try {
                    $msg = (object) array_merge($data, ['state' => 0, 'priority' => 0]);
                    $this->getDatabase()->insertObject('#__messages', $msg);
                } catch (\Throwable $e) {
                    $this->logTask($e->getMessage(), 'error');
                }
            }
        }
    }

    private function getRecipients(int $groupId): array
    {
        $ids = Access::getUsersByGroup($groupId, true);

        if (!$ids) {
            return [];
        }

        $db    = $this->getDatabase();
        $query = $this->newQuery()
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__users'))
            ->whereIn($db->quoteName('id'), array_map('intval', $ids))
            ->where($db->quoteName('block') . ' = 0');

        return array_map('intval', $db->setQuery($query)->loadColumn());
    }

    /**
     * createQuery() n'existe qu'à partir de Joomla 5 : repli sur getQuery(true) pour Joomla 4.4.
     */
    private function newQuery()
    {
        $db = $this->getDatabase();

        return method_exists($db, 'createQuery') ? $db->createQuery() : $db->getQuery(true);
    }

    private function editLink(int $id): string
    {
        $path = 'index.php?option=com_content&task=article.edit&id=' . $id;

        try {
            return Route::link('administrator', $path, false, Route::TLS_IGNORE, true);
        } catch (\Throwable $e) {
            return rtrim(Uri::root(), '/') . '/administrator/' . $path;
        }
    }
}
