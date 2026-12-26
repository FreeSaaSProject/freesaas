<?php
declare(strict_types=1);

/**
 * Retrieval over one owner's history: MySQL FULLTEXT, own IDF index, dense vectors, rank fusion.
 * Results always carry message ids, so every context fragment can be traced to its source.
 */
final class MemSearch
{
    private int $uid;
    /** @var array{k1:float,b:float,idf_pow:float,rrf_k:int,pool:int} */
    private array $p;

    /** @param array<string,int|float> $params overrides for tuning */
    public function __construct(MemScope $scope, array $params = [])
    {
        $this->uid = $scope->ownerId();
        $this->p = $params + ['k1' => 1.2, 'b' => 0.6, 'idf_pow' => 1.0, 'rrf_k' => 60, 'pool' => 60];
    }

    /**
     * @param array{method?:string,limit?:int,project_id?:int,exclude_chat_id?:int,all_branches?:bool,model?:string} $o
     *        method: fulltext | lexical | dense | hybrid
     * @return list<array<string,mixed>>
     */
    public function search(string $query, array $o = []): array
    {
        $limit = max(1, min(100, (int)($o['limit'] ?? 10)));
        $method = (string)($o['method'] ?? 'lexical');
        $pool = max($limit, (int)$this->p['pool']);
        $this->visible($o); // a foreign project id is refused even for an empty query
        switch ($method) {
            case 'fulltext':
                $ranked = $this->fulltext($query, $limit, $o);
                break;
            case 'lexical':
                $ranked = $this->lexical($query, $limit, $o);
                break;
            case 'dense':
                $ranked = $this->dense($query, $limit, $o);
                break;
            case 'hybrid':
                $ranked = array_slice($this->fuse([$this->lexical($query, $pool, $o), $this->dense($query, $pool, $o)]), 0, $limit, true);
                break;
            default:
                throw new InvalidArgumentException('Unknown search method');
        }

        return $this->load($ranked);
    }

    /**
     * Visibility: a chat of an isolated project sees only that project; everything else never sees
     * isolated projects. Applied inside SQL, before LIMIT.
     *
     * @param array<string,mixed> $o
     * @return array{0:string,1:list<int>}
     */
    private function visible(array $o): array
    {
        $sql = ' JOIN base_mem_chats c ON c.ID = k.CHAT_ID AND c.OWNER_USER_ID = k.OWNER_USER_ID WHERE k.OWNER_USER_ID = ?';
        $a = [$this->uid];
        if (empty($o['all_branches'])) {
            $sql .= ' AND k.ACTIVE = 1';
        }
        $pid = (int)($o['project_id'] ?? 0);
        $isolated = false;
        if ($pid > 0) {
            $p = ProjectsRepository::find($pid);
            if ($p === null || !ProjectsRepository::canUserAccess($p, $this->uid, false)) {
                throw new InvalidArgumentException(t('memory.err.not_found'));
            }
            $isolated = !empty($p['MEMORY_ISOLATED']);
        }
        if ($isolated) {
            $sql .= ' AND c.PROJECT_ID = ?';
            $a[] = $pid;
        } else {
            $sql .= ' AND c.PROJECT_ID NOT IN (SELECT ID FROM base_projects WHERE MEMORY_ISOLATED = 1)';
        }
        if ((int)($o['exclude_chat_id'] ?? 0) > 0) {
            $sql .= ' AND k.CHAT_ID <> ?';
            $a[] = (int)$o['exclude_chat_id'];
        }

        return [$sql, $a];
    }

    /** @param array<string,mixed> $o @return array<int,float> */
    public function fulltext(string $query, int $limit, array $o = []): array
    {
        $words = implode(' ', MemText::words($query));
        if ($words === '') {
            return [];
        }
        [$vis, $a] = $this->visible($o);
        $st = Database::pdo()->prepare(
            "SELECT k.ID, MATCH(k.BODY) AGAINST (? IN NATURAL LANGUAGE MODE) s FROM base_mem_chunks k{$vis}
             AND MATCH(k.BODY) AGAINST (? IN NATURAL LANGUAGE MODE) ORDER BY s DESC, k.ID DESC LIMIT {$limit}"
        );
        $st->execute(array_merge([$words], $a, [$words]));

        return array_map('floatval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** BM25 with document frequencies counted inside the owner's memory only. @param array<string,mixed> $o @return array<int,float> */
    public function lexical(string $query, int $limit, array $o = []): array
    {
        $terms = MemText::queryTerms($query);
        if ($terms === []) {
            return [];
        }
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT COUNT(*), AVG(TERMS) FROM base_mem_chunks WHERE OWNER_USER_ID = ?');
        $st->execute([$this->uid]);
        [$n, $avg] = $st->fetch(PDO::FETCH_NUM);
        if ((int)$n === 0) {
            return [];
        }
        $names = array_map('strval', array_keys($terms));
        $ph = implode(',', array_fill(0, count($names), '?'));
        $st = $pdo->prepare("SELECT TERM, COUNT(*) FROM base_mem_terms WHERE OWNER_USER_ID = ? AND TERM IN ({$ph}) GROUP BY TERM");
        $st->execute(array_merge([$this->uid], $names));
        $case = '';
        $ca = [];
        foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $term => $df) {
            $idf = log(1 + ($n - $df + 0.5) / ($df + 0.5));
            $case .= ' WHEN ? THEN ' . sprintf('%.6F', $terms[$term] * ($idf ** $this->p['idf_pow']));
            $ca[] = (string)$term;
        }
        if ($ca === []) {
            return [];
        }
        [$vis, $va] = $this->visible($o);
        $k1 = sprintf('%.4F', $this->p['k1']);
        $norm = sprintf('%.6F + %.6F * k.TERMS', $this->p['k1'] * (1 - $this->p['b']), $this->p['k1'] * $this->p['b'] / max(1.0, (float)$avg));
        $in = implode(',', array_fill(0, count($ca), '?'));
        $st = $pdo->prepare(
            "SELECT k.ID, SUM((CASE t.TERM{$case} ELSE 0 END) * t.TF * ({$k1} + 1) / (t.TF + {$norm})) s
             FROM base_mem_terms t JOIN base_mem_chunks k ON k.ID = t.CHUNK_ID{$vis}
             AND t.OWNER_USER_ID = ? AND t.TERM IN ({$in}) GROUP BY k.ID ORDER BY s DESC, k.ID DESC LIMIT {$limit}"
        );
        $st->execute(array_merge($ca, $va, [$this->uid], $ca));

        return array_map('floatval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** Sign-bit prefilter in SQL, exact cosine on the shortlist. @param array<string,mixed> $o @return array<int,float> */
    public function dense(string $query, int $limit, array $o = []): array
    {
        $model = (string)($o['model'] ?? MemEmbed::model());
        $q = MemEmbed::query($query, $model);
        [$vis, $a] = $this->visible($o);
        $dist = [];
        foreach (MemEmbed::bits($q) as $i => $hex) {
            $dist[] = "BIT_COUNT(v.B{$i} ^ 0x{$hex})";
        }
        $short = max(200, $limit * 8);
        $st = Database::pdo()->prepare(
            'SELECT k.ID, v.VEC FROM base_mem_vectors v JOIN base_mem_chunks k ON k.ID = v.CHUNK_ID' . $vis
            . ' AND v.OWNER_USER_ID = ? AND v.MODEL = ? ORDER BY ' . implode(' + ', $dist) . " LIMIT {$short}"
        );
        $st->execute(array_merge($a, [$this->uid, $model]));
        $out = [];
        while ($r = $st->fetch(PDO::FETCH_NUM)) {
            $s = 0.0;
            foreach (array_values((array)unpack('g*', $r[1])) as $i => $x) {
                $s += $x * $q[$i];
            }
            $out[(int)$r[0]] = $s;
        }
        arsort($out);

        return array_slice($out, 0, $limit, true);
    }

    /** Reciprocal rank fusion. @param list<array<int,float>> $lists @return array<int,float> */
    public function fuse(array $lists): array
    {
        $out = [];
        foreach ($lists as $l) {
            $rank = 0;
            foreach ($l as $id => $_s) {
                $out[$id] = ($out[$id] ?? 0.0) + 1 / ($this->p['rrf_k'] + ++$rank);
            }
        }
        arsort($out);

        return $out;
    }

    /** @param array<int,float> $ranked @return list<array<string,mixed>> */
    private function load(array $ranked): array
    {
        if ($ranked === []) {
            return [];
        }
        $in = implode(',', array_map('intval', array_keys($ranked)));
        $st = Database::pdo()->prepare(
            "SELECT k.ID chunk_id, k.CHAT_ID chat_id, k.MESSAGE_ID message_id, k.ROLE role, k.BODY body, k.DT dt, k.ACTIVE active,
                    c.TITLE chat_title, c.PROJECT_ID project_id, c.EGRESS_ALLOWED egress_allowed
             FROM base_mem_chunks k JOIN base_mem_chats c ON c.ID = k.CHAT_ID AND c.OWNER_USER_ID = k.OWNER_USER_ID
             WHERE k.OWNER_USER_ID = ? AND k.ID IN ({$in})"
        );
        $st->execute([$this->uid]);
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[(int)$r['chunk_id']] = $r;
        }
        $out = [];
        foreach ($ranked as $id => $s) {
            if (isset($rows[$id])) {
                $out[] = $rows[$id] + ['score' => $s];
            }
        }

        return $out;
    }
}
