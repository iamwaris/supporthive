<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Database;
use App\Domain\TransactionType;
use App\Services\TransactionService;
use PHPUnit\Framework\TestCase;
use Tests\Support\BranchFixture;
use Tests\Support\ControllerActionRunner;
use Tests\Support\RouteDispatch;

/**
 * CLEANUP-1 (2026-12-04): the employee, new-joiner, salary-notice and
 * employee document modules were removed with their data. Their URLs,
 * including the public links already emailed out, must now be plain 404s,
 * and the screens that remain must render exactly as before. A salary
 * expense that "Mark as paid" once posted is now an ordinary expense, so it
 * voids from the ledger like any other.
 */
final class EmployeeModulesRemovedTest extends TestCase
{
    private const EMAIL = 'cleanup-admin@test.local';
    private const CSRF = 'cleanup-test-token';

    private int $branchId;
    private int $adminId;
    private int $accountId;
    private int $salariesId;

    protected function setUp(): void
    {
        $_SESSION = [];
        $this->cleanUp();
        $db = Database::instance();

        $this->branchId = BranchFixture::create('CU');
        $this->adminId = $db->insert('users', [
            'name' => 'Cleanup Admin',
            'email' => self::EMAIL,
            'password_hash' => password_hash('unused-in-this-test', PASSWORD_DEFAULT),
            'role' => 'admin',
            'branch_id' => $this->branchId,
            'status' => 'active',
        ]);
        $this->accountId = $db->insert('accounts', [
            'branch_id' => $this->branchId,
            'name' => 'CU Bank',
            'type' => 'bank',
            'opening_balance' => '100000.00',
            'opening_date' => '2026-01-01',
            'is_active' => 1,
        ]);
        $this->salariesId = $db->insert('categories', [
            'branch_id' => $this->branchId,
            'name' => 'Salaries',
            'type' => 'expense',
            'is_active' => 1,
        ]);

        $_SESSION['_auth_user_id'] = $this->adminId;
        $_SESSION['_active_branch_id'] = $this->branchId;
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
        $_SESSION = [];
    }

    /** @return iterable<string,array{string}> */
    public static function removedPaths(): iterable
    {
        $token = str_repeat('ab', 32);

        yield 'employees' => ['/employees'];
        yield 'employee profile' => ['/employees/1'];
        yield 'employee documents' => ['/employee-documents'];
        yield 'joiners' => ['/joiners'];
        yield 'public joining link' => ['/join/' . $token];
        yield 'joining form submitted page' => ['/join/submitted'];
        yield 'salary notices' => ['/salary-notices'];
        yield 'public salary notice link' => ['/salary-notice/' . $token];
        yield 'employee portal' => ['/portal'];
    }

    /**
     * @dataProvider removedPaths
     */
    public function testRemovedModuleUrlsAre404ForAnAdmin(string $path): void
    {
        self::assertSame(404, $this->get($path, $this->adminSession())['status'], $path);
    }

    /**
     * @dataProvider removedPaths
     */
    public function testRemovedModuleUrlsAre404SignedOut(string $path): void
    {
        self::assertSame(404, $this->get($path, [])['status'], $path);
    }

    /** @return iterable<string,array{string}> */
    public static function keptPages(): iterable
    {
        yield 'dashboard' => ['/dashboard'];
        yield 'transactions' => ['/transactions'];
        yield 'accounts' => ['/accounts'];
        yield 'receivables' => ['/receivables'];
        yield 'payables' => ['/payables'];
        yield 'users' => ['/users'];
        yield 'categories' => ['/categories'];
        yield 'reports' => ['/reports'];
        yield 'settings' => ['/settings'];
    }

    /**
     * @dataProvider keptPages
     */
    public function testKeptPagesStillRenderForAnAdmin(string $path): void
    {
        $response = $this->get($path, $this->adminSession());

        self::assertSame(200, $response['status'], $path);
        self::assertStringNotContainsString('/salary-notices', $response['body'], $path);
        self::assertStringNotContainsString('/employees', $response['body'], $path);
    }

    public function testASalariesExpenseVoidsFromTheLedgerLikeAnyOther(): void
    {
        $transactionId = TransactionService::post([
            'type' => TransactionType::Expense,
            'amount' => '45000.00',
            'account_id' => $this->accountId,
            'category_id' => $this->salariesId,
            'transaction_date' => '2026-12-01',
            'description' => 'CU Salary November 2026',
        ]);

        $response = ControllerActionRunner::run(
            RouteDispatch::class,
            'dispatch',
            $this->adminSession() + ['_csrf_token' => self::CSRF, '_csrf_issued_at' => time()],
            ['_csrf' => self::CSRF, 'void_reason' => 'Paid twice'],
            [],
            'POST',
            ['uri' => '/transactions/' . $transactionId . '/void']
        );

        self::assertSame(302, $response['status']);
        $row = Database::instance()->first('SELECT status, void_reason FROM transactions WHERE id = :id', [
            'id' => $transactionId,
        ]);
        self::assertSame('void', $row['status'] ?? null);
        self::assertSame('Paid twice', $row['void_reason'] ?? null);
    }

    /** @return array<string,mixed> */
    private function adminSession(): array
    {
        return ['_auth_user_id' => $this->adminId, '_active_branch_id' => $this->branchId];
    }

    /**
     * @param array<string,mixed> $session
     * @return array{status:int,body:string,session:array<string,mixed>}
     */
    private function get(string $path, array $session): array
    {
        return ControllerActionRunner::run(RouteDispatch::class, 'dispatch', $session, [], [], 'GET', ['uri' => $path]);
    }

    private function cleanUp(): void
    {
        $db = Database::instance();
        $db->run(
            'DELETE t FROM transactions t JOIN accounts a ON a.id = t.account_id WHERE a.name = :n',
            ['n' => 'CU Bank']
        );
        $db->run(
            "DELETE a FROM audit_log a JOIN branches b ON b.id = a.branch_id WHERE b.name LIKE 'CU Branch %'"
        );
        $db->run("DELETE c FROM categories c JOIN branches b ON b.id = c.branch_id WHERE b.name LIKE 'CU Branch %'");
        $db->delete('accounts', 'name = :n', ['n' => 'CU Bank']);
        $db->delete('users', 'email = :e', ['e' => self::EMAIL]);
        $db->run("DELETE s FROM settings s JOIN branches b ON b.id = s.branch_id WHERE b.name LIKE 'CU Branch %'");
        $db->run("DELETE FROM branches WHERE name LIKE 'CU Branch %'");
    }
}
