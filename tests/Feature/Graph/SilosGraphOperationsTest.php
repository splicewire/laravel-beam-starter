<?php

namespace Tests\Feature\Graph;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Rushing\PermissionCascade\Policies\BaseModelPolicy;
use Splicewire\Beam\Taxonomy\Models\Silo;
use Tests\TestCase;

/**
 * graph-operations 05 — `silos` is the first consumer. PROOF, in-process HTTP (coord-permitted path),
 * on a fresh install of the host, sqlite :memory:.
 *
 * The taxonomy candidate declares `graph: new ParentEdge('parent_id', label: 'name')` on the `silos`
 * registration; beam derives the four read operations over silos' OWN row-scoped query. The host adopts
 * silos in routes/web.php (`->ops()`, above the page catch-all — D6/scope-2); this test seeds `parent_id`
 * fixtures and proves, through the normal kernel with no route reorder:
 *   - the four addresses answer with their declared outputs (exact: depth cuts, path order/edges, node label);
 *   - the ROW-SCOPE matrix, FOR EACH OF THE FOUR OPERATIONS: a silo outside the actor's row scope is absent
 *     from nodes, from every edge, from every path, and from every cycle;
 *   - the CONTROL: remove the scope and every one of those assertions flips (the out-of-scope silo reappears).
 *
 * The row scope is the resource's own `scope` closure: `SiloQuery::rowScope` -> `RowAuthorization::apply`
 * -> the bound model policy's `scopeForUser($query, $user)`. A {@see BaseModelPolicy} subclass with a
 * deterministic `scopeForUser` controls which silos are in scope, exercising the real `RowAuthorization::apply`
 * seam (a graph is built from the same scoped query the list uses, D5). The read gate is left open on this
 * policy, since go05 proves the graph honours the row scope, not the gate (ticket 02's lane).
 */
class SilosGraphOperationsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string,string> name => uuid */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        // The host adopts silos in routes/web.php (mount above the beam-ux page catch-all); the four graph
        // routes are registered at boot, in natural order, and win GET /silos/graph with no test-side mount
        // or reorder (route:list evidence). This test only binds the controllable row-scope policy + seeds.
        Gate::policy(Silo::class, ScopedSiloTestPolicy::class);
        ScopedSiloTestPolicy::$onlyIds = null; // default: unscoped

        foreach (range(1, 7) as $i) {
            $this->ids["s{$i}"] = str_pad((string) $i, 36, '0', STR_PAD_LEFT);
        }
    }

    /** @param array<array{0:string,1:?string}> $edges name => parent name (null = root) */
    private function seedSilos(array $edges): void
    {
        DB::table('silos')->delete();
        $now = now();
        foreach ($edges as [$k, $parent]) {
            DB::table('silos')->insert([
                'id' => $this->ids[$k],
                'name' => strtoupper($k),
                'slug' => $k,
                'parent_id' => $parent !== null ? $this->ids[$parent] : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $this->actingAs(User::factory()->create());
    }

    /**
     * Tree used by the four-addresses + slice/neighbours/path matrix:
     *   s1 ─┬ s2 ─ s3
     *       ├ s4
     *       └ s5 ─ s7       (s5 is the out-of-scope target; s7 is an IN-scope child of it, for N3)
     */
    private function seedTree(): void
    {
        $this->seedSilos([['s1', null], ['s2', 's1'], ['s3', 's2'], ['s4', 's1'], ['s5', 's1'], ['s7', 's5']]);
    }

    /**
     * Cycle fixture for graph.cycles: an IN-scope 2-cycle s2<->s3 and an OUT-of-scope 2-cycle s1<->s5.
     */
    private function seedCycles(): void
    {
        $this->seedSilos([['s4', 's1'], ['s1', 's5'], ['s5', 's1'], ['s2', 's3'], ['s3', 's2']]);
    }

    /** @return list<string> the node ids of a response node list */
    private function nodeIds(?array $nodes): array
    {
        return array_values(array_map(fn (array $n): string => $n['id'], $nodes ?? []));
    }

    /** @return list<string> every node id appearing in any cycle */
    private function cycleNodeIds(?array $cycles): array
    {
        $ids = [];
        foreach ($cycles ?? [] as $cycle) {
            foreach ($cycle['nodes'] ?? [] as $n) {
                $ids[] = $n['id'];
            }
        }

        return array_values(array_unique($ids));
    }

    // ── done-when 1: the four addresses answer with their declared outputs ───────────────────────────────

    public function test_the_four_addresses_answer_with_their_declared_outputs(): void
    {
        $this->seedTree();

        // graph — the whole scoped snapshot: 6 nodes {id,type,resource,label}, 5 parent→child edges.
        $slice = $this->getJson('/silos/graph?depth=10&limit=100')->assertOk();
        $this->assertSame(['id', 'type', 'resource', 'label'], array_keys($slice->json('data.nodes.0')));
        $this->assertSame('silos', $slice->json('data.nodes.0.resource'));
        $this->assertCount(6, $slice->json('data.nodes'));
        $this->assertCount(5, $slice->json('data.edges'));
        // label: 'name' — the s1 node's label is the silo NAME ('S1'), not its id.
        $s1 = collect($slice->json('data.nodes'))->firstWhere('id', $this->ids['s1']);
        $this->assertSame('S1', $s1['label']);

        // graph.neighbours — descendants of s1 to DEPTH 1: s2,s4,s5 only (depth cuts s3 and s7 at depth 2).
        $d1 = $this->getJson("/silos/{$this->ids['s1']}/graph/neighbours?direction=descendants&depth=1&limit=100")->assertOk();
        $d1ids = $this->nodeIds($d1->json('data.nodes'));
        $this->assertContains($this->ids['s2'], $d1ids);
        $this->assertContains($this->ids['s4'], $d1ids);
        $this->assertContains($this->ids['s5'], $d1ids);
        $this->assertNotContains($this->ids['s3'], $d1ids);
        $this->assertNotContains($this->ids['s7'], $d1ids);

        // graph.neighbours — ancestors of s3: s2 then s1.
        $anc = $this->getJson("/silos/{$this->ids['s3']}/graph/neighbours?direction=ancestors&depth=10&limit=100")->assertOk();
        $ancIds = $this->nodeIds($anc->json('data.nodes'));
        $this->assertContains($this->ids['s2'], $ancIds);
        $this->assertContains($this->ids['s1'], $ancIds);

        // graph.path — s1 to s3: ORDER s1,s2,s3 and 2 edges that connect them in order.
        $path = $this->getJson("/silos/{$this->ids['s1']}/graph/path?target={$this->ids['s3']}")->assertOk();
        $this->assertSame([$this->ids['s1'], $this->ids['s2'], $this->ids['s3']], $this->nodeIds($path->json('data.nodes')));
        $this->assertCount(2, $path->json('data.edges'));

        // graph.cycles — a tree has none.
        $cycles = $this->getJson('/silos/graph/cycles?limit=100')->assertOk();
        $this->assertSame([], $cycles->json('data.cycles'));
    }

    // ── done-when 2: the row-scope matrix (slice / neighbours / path) + its control ─────────────────────

    public function test_row_scope_matrix_slice_neighbours_and_path(): void
    {
        $this->seedTree();
        // In scope: s1..s4 and s7 (an in-scope child of the OUT-of-scope s5).
        $inScope = [$this->ids['s1'], $this->ids['s2'], $this->ids['s3'], $this->ids['s4'], $this->ids['s7']];
        ScopedSiloTestPolicy::$onlyIds = $inScope;

        // nodes: s5 absent; count 5.
        $slice = $this->getJson('/silos/graph?depth=10&limit=100')->assertOk();
        $this->assertNotContains($this->ids['s5'], $this->nodeIds($slice->json('data.nodes')));
        $this->assertCount(5, $slice->json('data.nodes'));
        // edges: none touches s5 (s1→s5 and s5→s7 are both dropped).
        foreach ($slice->json('data.edges') as $e) {
            $this->assertNotContains($this->ids['s5'], [$e['from'], $e['to']]);
        }

        // neighbours (descendants of s1): s5 absent, and s7 unreachable (its only path runs through s5).
        $sub = $this->getJson("/silos/{$this->ids['s1']}/graph/neighbours?direction=descendants&depth=10&limit=100")->assertOk();
        $subIds = $this->nodeIds($sub->json('data.nodes'));
        $this->assertNotContains($this->ids['s5'], $subIds);
        $this->assertNotContains($this->ids['s7'], $subIds);

        // N3 — ancestors direction THROUGH an out-of-scope row: s7's walk stops at the scope edge (s5 dropped).
        $ancS7 = $this->getJson("/silos/{$this->ids['s7']}/graph/neighbours?direction=ancestors&depth=10&limit=100")->assertOk();
        $this->assertNotContains($this->ids['s5'], $this->nodeIds($ancS7->json('data.nodes')));
        $this->assertNotContains($this->ids['s1'], $this->nodeIds($ancS7->json('data.nodes')));

        // N3 — the out-of-scope ANCHOR as the source: s5 is not a node in the actor's scoped graph, so
        // addressing it as the subject is 404 — the strongest row-scope guarantee (an out-of-scope row is
        // not even reachable as a subject, let alone traversable).
        $this->getJson("/silos/{$this->ids['s5']}/graph/neighbours?direction=descendants&depth=10&limit=100")->assertNotFound();

        // path FROM an in-scope source TO an out-of-scope target: exact EMPTY path (no nodes, no edges).
        $path = $this->getJson("/silos/{$this->ids['s1']}/graph/path?target={$this->ids['s5']}")->assertOk();
        $this->assertSame([], $this->nodeIds($path->json('data.nodes')));
        $this->assertSame([], $path->json('data.edges'));

        // ── CONTROL (N2): remove the scope — EVERY assertion above flips. ──
        ScopedSiloTestPolicy::$onlyIds = null;

        $slice = $this->getJson('/silos/graph?depth=10&limit=100')->assertOk();
        $this->assertContains($this->ids['s5'], $this->nodeIds($slice->json('data.nodes')));
        $this->assertCount(6, $slice->json('data.nodes'));
        $touchesS5 = collect($slice->json('data.edges'))->contains(fn ($e) => in_array($this->ids['s5'], [$e['from'], $e['to']], true));
        $this->assertTrue($touchesS5);

        $sub = $this->getJson("/silos/{$this->ids['s1']}/graph/neighbours?direction=descendants&depth=10&limit=100")->assertOk();
        $this->assertContains($this->ids['s5'], $this->nodeIds($sub->json('data.nodes')));
        $this->assertContains($this->ids['s7'], $this->nodeIds($sub->json('data.nodes')));

        $ancS7 = $this->getJson("/silos/{$this->ids['s7']}/graph/neighbours?direction=ancestors&depth=10&limit=100")->assertOk();
        $this->assertContains($this->ids['s5'], $this->nodeIds($ancS7->json('data.nodes')));

        // the out-of-scope anchor now resolves: s5 as the subject is 200 (in scope).
        $this->getJson("/silos/{$this->ids['s5']}/graph/neighbours?direction=descendants&depth=10&limit=100")->assertOk();

        $path = $this->getJson("/silos/{$this->ids['s1']}/graph/path?target={$this->ids['s5']}")->assertOk();
        $this->assertSame([$this->ids['s1'], $this->ids['s5']], $this->nodeIds($path->json('data.nodes')));
    }

    // ── done-when 2 (B1): the row-scope matrix for graph.cycles + its control ───────────────────────────

    public function test_row_scope_matrix_for_cycles(): void
    {
        $this->seedCycles(); // in-scope cycle s2<->s3; out-of-scope cycle s1<->s5
        ScopedSiloTestPolicy::$onlyIds = [$this->ids['s1'], $this->ids['s2'], $this->ids['s3'], $this->ids['s4']];

        // scoped: cycles ANSWERS under the scope (the in-scope s2<->s3 cycle), but NO cycle contains s5.
        $scoped = $this->getJson('/silos/graph/cycles?limit=100')->assertOk();
        $scopedCycleIds = $this->cycleNodeIds($scoped->json('data.cycles'));
        $this->assertContains($this->ids['s2'], $scopedCycleIds);
        $this->assertContains($this->ids['s3'], $scopedCycleIds);
        $this->assertNotContains($this->ids['s5'], $scopedCycleIds);

        // control: remove the scope — a cycle containing s5 now appears.
        ScopedSiloTestPolicy::$onlyIds = null;
        $control = $this->getJson('/silos/graph/cycles?limit=100')->assertOk();
        $this->assertContains($this->ids['s5'], $this->cycleNodeIds($control->json('data.cycles')));
    }
}

/** A controllable row-scope policy: exercises RowAuthorization::apply's `scopeForUser` seam deterministically. */
class ScopedSiloTestPolicy extends BaseModelPolicy
{
    /** @var array<string>|null null => unscoped (all rows); array => only these ids */
    public static ?array $onlyIds = null;

    public function scopeForUser($query, ?Authenticatable $user = null)
    {
        if (self::$onlyIds === null) {
            return $query;
        }

        return $query->whereIn($query->getModel()->getTable().'.id', self::$onlyIds);
    }

    public function viewAny(?Authenticatable $user = null): bool
    {
        return true;
    }

    public function view(?Authenticatable $user = null, $model = null): bool
    {
        return true;
    }
}
