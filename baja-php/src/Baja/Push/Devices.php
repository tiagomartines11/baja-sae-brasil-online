<?php
declare(strict_types=1);

namespace Baja\Push;

use PDO;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;

/**
 * The devices that turned notifications on, and what each one follows.
 *
 * Nobody logs in for this. A device is known by its address, which only its
 * browser, its push service and we know: whoever has it may change what the
 * device follows, and nobody else can. So it is a secret. No method here
 * returns it.
 */
final class Devices
{
    /** More teams than any event has. */
    private const MAX_FOLLOWED = 300;
    private const DAY_MS = 86_400_000;

    public function __construct(
        private ConnectionInterface $con,
        private Settings $settings,
        /** The program of the site the request came to. */
        private string $programId,
        private int $nowMs,
    ) {
    }

    public static function forRequest(string $programId): self
    {
        return new self(Propel::getWriteConnection('resultados'), Settings::fromEnv(), $programId, Notifications::nowMs());
    }

    /**
     * Keeps a device's address and keys, as its browser has them now.
     *
     * A browser may replace its address at any time. $previous is the one it
     * had: the new one takes its place, with everything it followed.
     *
     * @param ?string $follow an event that a device seen for the first time starts to follow
     * @param callable(): void $beforeCreating throws to refuse one more device
     * @return ?int its id; null when $previous was given and is not known, so there is nothing to continue
     * @throws Refused
     */
    public function save(string $address, string $p256dh, string $auth, ?string $previous, ?string $follow, callable $beforeCreating): ?int
    {
        $service = Address::service($address) ?? throw new Refused('Este navegador usa um serviço de notificações que não conhecemos.');
        if ($this->settings->publicKey === null) {
            throw new Refused('As notificações não estão disponíveis agora.');
        }
        self::requireKeys($p256dh, $auth);

        return Transaction::run($this->con, function () use ($address, $p256dh, $auth, $previous, $follow, $beforeCreating, $service): ?int {
            $id = $this->idOf($address);
            $old = $previous === null || $previous === $address ? null : $this->idOf($previous);
            if ($id === null && $old === null) {
                if ($previous !== null && $previous !== $address && $follow === null) {
                    return null;
                }
                $beforeCreating();
                $this->execute(
                    'INSERT INTO push_aparelho (programa_id, endereco_hash, endereco, p256dh, auth, servico, par, criado_em, visto_em)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)',
                    [$this->programId, Address::hash($address), $address, $p256dh, $auth, $service, $this->settings->pair(), $this->nowMs, $this->nowMs]
                );
                $id = (int) $this->con->lastInsertId();
                if ($follow !== null) {
                    $this->follow($id, $follow, Audience::EVENT_IN_GENERAL, true);
                }
                return $id;
            }
            if ($id !== null && $old !== null) {
                // Both are known: one device from here on, following what either did.
                $this->execute('INSERT IGNORE INTO push_segue (evento_id, equipe_id, aparelho_id) SELECT evento_id, equipe_id, ? FROM push_segue WHERE aparelho_id = ?', [$id, $old]);
                $this->execute('DELETE FROM push_aparelho WHERE id = ?', [$old]);
            }
            $id ??= $old;
            $this->execute(
                'UPDATE push_aparelho SET endereco_hash = ?, endereco = ?, p256dh = ?, auth = ?, servico = ?, par = ?, visto_em = ?, falhas = 0, falha_desde = NULL WHERE id = ?',
                [Address::hash($address), $address, $p256dh, $auth, $service, $this->settings->pair(), $this->nowMs, $id]
            );
            return $id;
        });
    }

    /** The device with this address, at this site, or null. */
    public function find(string $address): ?int
    {
        return $this->idOf($address);
    }

    /** Its owner opened the page. Once a day is enough to know that it is in use. */
    public function markSeen(int $id): void
    {
        $this->execute('UPDATE push_aparelho SET visto_em = ? WHERE id = ? AND visto_em < ?', [$this->nowMs, $id, $this->nowMs - self::DAY_MS]);
    }

    /**
     * What the page shows, as it is stored.
     *
     * @return array<string, mixed>
     */
    public function describe(int $id): array
    {
        $device = $this->rows('SELECT par, de_verdade FROM push_aparelho WHERE id = ?', [$id])[0];
        return [
            // Made with another VAPID pair: the browser has to subscribe again.
            'needs_renewal' => $device['par'] !== $this->settings->pair(),
            'receives_for_real' => $this->settings->isReal() || (bool) $device['de_verdade'],
            'follows' => array_map(
                static fn(array $row): array => ['event' => $row['evento_id'], 'team' => (int) $row['equipe_id'] ?: null],
                $this->rows('SELECT evento_id, equipe_id FROM push_segue WHERE aparelho_id = ? ORDER BY evento_id, equipe_id', [$id])
            ),
        ];
    }

    /**
     * @param int $team a team's number, or Audience::EVENT_IN_GENERAL
     * @throws Refused
     */
    public function follow(int $id, string $eventId, int $team, bool $follows): void
    {
        if (!$follows) {
            $this->execute('DELETE FROM push_segue WHERE aparelho_id = ? AND evento_id = ? AND equipe_id = ?', [$id, $eventId, $team]);
            return;
        }
        if (!$this->canBeFollowed($eventId)) {
            throw new Refused('Este evento não pode ser seguido: já terminou, é de teste ou não existe.');
        }
        if ($team !== Audience::EVENT_IN_GENERAL && $this->rows('SELECT 1 FROM equipe WHERE evento_id = ? AND equipe_id = ?', [$eventId, $team]) === []) {
            throw new Refused('Esta equipe não é deste evento.');
        }
        if ((int) $this->rows('SELECT COUNT(*) AS n FROM push_segue WHERE aparelho_id = ?', [$id])[0]['n'] >= self::MAX_FOLLOWED) {
            throw new Refused('Este aparelho já segue equipes demais.');
        }
        $this->execute('INSERT IGNORE INTO push_segue (evento_id, equipe_id, aparelho_id) VALUES (?, ?, ?)', [$eventId, $team, $id]);
    }

    public function remove(int $id): void
    {
        $this->execute('DELETE FROM push_aparelho WHERE id = ?', [$id]);
    }

    /** Whether it receives even while PUSH_MODO is "captura". */
    public function receiveForReal(int $id, bool $really): void
    {
        $this->execute('UPDATE push_aparelho SET de_verdade = ? WHERE id = ?', [(int) $really, $id]);
    }

    /**
     * The events of this site that can be followed now, the one under way first.
     * Never a test event: nothing is sent about one.
     *
     * @param ?string $asked one more, that is not listed on the site
     * @return list<array{id: string, title: string, test: false}>
     */
    public function events(?string $asked = null): array
    {
        [$in, $programs] = $this->programs();
        return array_map(
            static fn(array $row): array => ['id' => $row['evento_id'], 'title' => (string) $row['titulo'], 'test' => false],
            $this->rows(
                'SELECT e.evento_id, e.titulo FROM evento e WHERE NOT COALESCE(' . FollowPeriod::IS_OVER . ", 0) AND e.teste = 0 AND e.programa_id IN ($in)
                  AND (e.ativo = 1 OR e.em_andamento = 1 OR e.evento_id = ?) ORDER BY e.em_andamento DESC, e.data_inicio IS NULL, e.data_inicio, e.evento_id",
                [FollowPeriod::today($this->nowMs), ...$programs, $asked ?? '']
            )
        );
    }

    /** @return list<array{number: int, name: string, school: string}> */
    public function teams(string $eventId): array
    {
        return array_map(
            static fn(array $row): array => ['number' => (int) $row['equipe_id'], 'name' => (string) $row['equipe'], 'school' => (string) $row['escola']],
            $this->rows('SELECT equipe_id, equipe, escola FROM equipe WHERE evento_id = ? AND equipe_id > 0 AND presente = 1 ORDER BY equipe_id', [$eventId])
        );
    }

    private function canBeFollowed(string $eventId): bool
    {
        [$in, $programs] = $this->programs();
        return $this->rows(
            'SELECT 1 FROM evento e WHERE e.evento_id = ? AND NOT COALESCE(' . FollowPeriod::IS_OVER . ", 0) AND e.teste = 0 AND e.programa_id IN ($in)",
            [$eventId, FollowPeriod::today($this->nowMs), ...$programs]
        ) !== [];
    }

    /** @return array{string, list<string>} */
    private function programs(): array
    {
        $programs = [$this->programId, ...(new \Baja\Programa\ProgramaResolver($this->con))->descendantsOf($this->programId)];
        return [implode(',', array_fill(0, count($programs), '?')), $programs];
    }

    private function idOf(string $address): ?int
    {
        $rows = $this->rows('SELECT id FROM push_aparelho WHERE endereco_hash = ? AND programa_id = ?', [Address::hash($address), $this->programId]);
        return $rows === [] ? null : (int) $rows[0]['id'];
    }

    /**
     * The keys must be usable. With bad ones, encrypting would fail at every
     * message, and look like a mistake of ours.
     */
    private static function requireKeys(string $p256dh, string $auth): void
    {
        $point = preg_match('/^[A-Za-z0-9_-]{87}$/D', $p256dh) === 1 ? (string) base64_decode(strtr($p256dh, '-_', '+/')) : '';
        // The fixed start of a P-256 public key in the format OpenSSL reads.
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $point;
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        if (strlen($point) !== 65 || $point[0] !== "\x04" || openssl_pkey_get_public($pem) === false || preg_match('/^[A-Za-z0-9_-]{22}$/D', $auth) !== 1) {
            throw new Refused('O navegador enviou uma inscrição inválida. Desligue e ligue de novo.');
        }
    }

    /** @param list<mixed> $values @return list<array<string, mixed>> */
    private function rows(string $sql, array $values): array
    {
        $statement = $this->con->prepare($sql);
        $statement->execute($values);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @param list<mixed> $values */
    private function execute(string $sql, array $values): void
    {
        $this->con->prepare($sql)->execute($values);
    }
}
