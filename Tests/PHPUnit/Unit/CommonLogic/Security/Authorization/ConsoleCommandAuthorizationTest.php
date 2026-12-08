<?php
namespace exface\Core\Tests\PHPUnit\Unit\CommonLogic\Security\Authorization;

use exface\Core\CommonLogic\Security\Authorization\ConsoleCommandAuthorizationPoint;
use exface\Core\CommonLogic\Security\Authorization\ConsoleCommandAuthorizationPolicy;
use exface\Core\DataTypes\PolicyEffectDataType;
use exface\Core\DataTypes\PolicyTargetDataType;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Exceptions\Security\AccessPermissionDeniedError;
use exface\Core\Interfaces\Log\LoggerInterface;
use exface\Core\Interfaces\Security\SecurityManagerInterface;
use exface\Core\Interfaces\UserInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Specifies who gets privileged console permissions (catch-all regular expressions and command chains).
 *
 * WHY: the privilege decision is the only thing standing between a catch-all console entry and arbitrary
 * shell access. It must fail closed in every unclear situation - anonymous users, a missing or disabled
 * authorization point, no permitting policy - and it must leave a trace when it grants something. No
 * database or installed model is needed: the workbench and the security services are mocked.
 */
#[AllowMockObjectsWithoutExpectations]
class ConsoleCommandAuthorizationTest extends TestCase
{
    /**
     * Builds a workbench whose security manager returns the given point (or throws) and the given user.
     *
     * @param ConsoleCommandAuthorizationPoint|\Throwable $pointOrError
     * @param UserInterface $user
     * @param LoggerInterface $logger
     * @return WorkbenchInterface
     */
    private function createWorkbench($pointOrError, UserInterface $user, LoggerInterface $logger) : WorkbenchInterface
    {
        $security = $this->createMock(SecurityManagerInterface::class);
        if ($pointOrError instanceof \Throwable) {
            $security->method('getAuthorizationPoint')->willThrowException($pointOrError);
        } else {
            $security->method('getAuthorizationPoint')->willReturn($pointOrError);
        }
        $security->method('getAuthenticatedUser')->willReturn($user);
        $workbench = $this->createMock(WorkbenchInterface::class);
        $workbench->method('getSecurity')->willReturn($security);
        $workbench->method('getLogger')->willReturn($logger);
        return $workbench;
    }

    /**
     * Creates a user mock with the given name and anonymity.
     *
     * @param string $username
     * @param bool $anonymous
     * @return UserInterface
     */
    private function createUser(string $username = 'admin', bool $anonymous = false) : UserInterface
    {
        $user = $this->createMock(UserInterface::class);
        $user->method('getUsername')->willReturn($username);
        $user->method('isAnonymous')->willReturn($anonymous);
        return $user;
    }

    /**
     * A permitted user is privileged, and the use is logged with user, source and command.
     */
    public function testPrivilegeCheckGrantsAndLogsForPermittedUser() : void
    {
        $point = $this->createMock(ConsoleCommandAuthorizationPoint::class);
        $point->expects($this->once())->method('isPrivileged')->with('calc.exe')->willReturn(true);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('notice')->with($this->logicalAnd(
            $this->stringContains('"admin"'),
            $this->stringContains('Console widget "git"'),
            $this->stringContains('calc.exe')
        ));
        $check = ConsoleCommandAuthorizationPoint::createPrivilegeCheck($this->createWorkbench($point, $this->createUser(), $logger), 'calc.exe', 'Console widget "git"');
        $this->assertTrue($check());
    }

    /**
     * Without a permitting policy, nothing is granted and nothing is logged as a privileged use.
     */
    public function testPrivilegeCheckDeniesWhenPointDenies() : void
    {
        $point = $this->createMock(ConsoleCommandAuthorizationPoint::class);
        $point->method('isPrivileged')->willReturn(false);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('notice');
        $check = ConsoleCommandAuthorizationPoint::createPrivilegeCheck($this->createWorkbench($point, $this->createUser(), $logger), 'calc.exe', 'test');
        $this->assertFalse($check());
    }

    /**
     * Anonymous users are never privileged - the policies are not even asked.
     */
    public function testPrivilegeCheckDeniesAnonymousUsers() : void
    {
        $point = $this->createMock(ConsoleCommandAuthorizationPoint::class);
        $point->expects($this->never())->method('isPrivileged');
        $check = ConsoleCommandAuthorizationPoint::createPrivilegeCheck($this->createWorkbench($point, $this->createUser('guest', true), $this->createMock(LoggerInterface::class)), 'calc.exe', 'test');
        $this->assertFalse($check());
    }

    /**
     * If the authorization point is not available (e.g. the Core model is not installed yet), nobody is
     * privileged and the reason is logged.
     */
    public function testPrivilegeCheckFailsClosedWithoutAuthorizationPoint() : void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('logException');
        $check = ConsoleCommandAuthorizationPoint::createPrivilegeCheck($this->createWorkbench(new RuntimeException('Authorization point not found'), $this->createUser(), $logger), 'calc.exe', 'test');
        $this->assertFalse($check());
    }

    /**
     * Creating the check must not touch security services - consoles without privileged rules never need them.
     */
    public function testPrivilegeCheckIsLazy() : void
    {
        $workbench = $this->createMock(WorkbenchInterface::class);
        $workbench->expects($this->never())->method('getSecurity');
        $this->assertIsCallable(ConsoleCommandAuthorizationPoint::createPrivilegeCheck($workbench, 'calc.exe', 'test'));
    }

    /**
     * A disabled point grants nothing - unlike other authorization points, where "disabled" means "allow all".
     */
    public function testDisabledPointGrantsNothing() : void
    {
        $point = $this->getMockBuilder(ConsoleCommandAuthorizationPoint::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['authorize'])
            ->getMock();
        $point->expects($this->never())->method('authorize');
        $point->setDisabled(true);
        $this->assertFalse($point->isPrivileged('calc.exe'));
    }

    /**
     * An enabled point turns access-denied errors into "not privileged" and permits otherwise.
     */
    public function testEnabledPointFollowsPolicies() : void
    {
        $denying = $this->getMockBuilder(ConsoleCommandAuthorizationPoint::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['authorize'])
            ->getMock();
        $denying->method('authorize')->willThrowException($this->createStub(AccessPermissionDeniedError::class));
        $denying->setDisabled(false);
        $this->assertFalse($denying->isPrivileged('calc.exe'));

        $permitting = $this->getMockBuilder(ConsoleCommandAuthorizationPoint::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['authorize'])
            ->getMock();
        $permitting->method('authorize')->willReturn('calc.exe');
        $permitting->setDisabled(false);
        $this->assertTrue($permitting->isPrivileged('calc.exe'));
    }

    /**
     * Creates a policy for the SUPERUSER role with the given effect.
     *
     * @param string $effect PolicyEffectDataType::PERMIT or ::DENY
     * @return ConsoleCommandAuthorizationPolicy
     */
    private function createSuperuserPolicy(string $effect) : ConsoleCommandAuthorizationPolicy
    {
        $effectType = $this->createStub(PolicyEffectDataType::class);
        $effectType->method('__toString')->willReturn($effect);
        return new ConsoleCommandAuthorizationPolicy(
            $this->createStub(WorkbenchInterface::class),
            'Test policy',
            $effectType,
            [PolicyTargetDataType::USER_ROLE => 'exface.Core.SUPERUSER']
        );
    }

    /**
     * A policy applies only to users with its role and then has its own effect.
     */
    public function testPolicyAppliesToItsRoleOnly() : void
    {
        $superuser = $this->createUser();
        $superuser->method('hasRole')->willReturn(true);
        $other = $this->createUser('other');
        $other->method('hasRole')->willReturn(false);

        $this->assertTrue($this->createSuperuserPolicy(PolicyEffectDataType::PERMIT)->authorize($superuser)->isPermitted());
        $this->assertTrue($this->createSuperuserPolicy(PolicyEffectDataType::DENY)->authorize($superuser)->isDenied());
        $this->assertTrue($this->createSuperuserPolicy(PolicyEffectDataType::PERMIT)->authorize($other)->isNotApplicable());
    }

    /**
     * The shipped model must be restrictive: default DENY, deny-overrides, and only a SUPERUSER permit policy.
     *
     * WHY: these rows decide who gets arbitrary shell access after installing Core. A changed default effect
     * would silently make every console user privileged.
     */
    public function testShippedModelIsRestrictive() : void
    {
        $modelPath = __DIR__ . '/../../../../../../Model/';
        $points = json_decode(file_get_contents($modelPath . '15_AUTHORIZATION_POINT.json'), true)['rows'];
        $point = null;
        foreach ($points as $row) {
            if (str_ends_with($row['CLASS'], '\\ConsoleCommandAuthorizationPoint')) {
                $point = $row;
            }
        }
        $this->assertNotNull($point, 'Authorization point "Privileged console commands" missing in the model');
        $this->assertSame('D', $point['DEFAULT_EFFECT_IN_APP']);
        $this->assertSame('deny-overrides', $point['COMBINING_ALGORITHM_IN_APP']);
        $this->assertStringEndsWith('\\ConsoleCommandAuthorizationPolicy', $point['POLICY_PROTOTYPE_CLASS']);

        $policies = json_decode(file_get_contents($modelPath . 'Security/UserRoles/SUPERUSER/16_AUTHORIZATION_POLICY.json'), true)['rows'];
        $forPoint = array_values(array_filter($policies, fn($row) => $row['AUTHORIZATION_POINT'] === $point['UID']));
        $this->assertCount(1, $forPoint);
        $this->assertSame('P', $forPoint[0]['EFFECT']);
        $this->assertSame('0x11ea6c428d7e7e9fa3480205857feb80', $forPoint[0]['TARGET_USER_ROLE']);
    }
}
