<?php

declare(strict_types=1);

namespace Mautic\UserBundle\Command;

use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\RoleRepository;
use Mautic\UserBundle\Model\RoleModel;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Rayyan: creates or updates roles, matched by name, from a JSON definition,
 * so roles live in configuration rather than being set up by hand. Roles not
 * in the definition are left alone; administrator roles are never changed.
 *
 *   {"Marketer": {"description": "...", "permissions": {"email:emails": ["viewown", "create"]}}}
 */
#[AsCommand(
    name: 'mautic:roles:sync',
    description: 'Create or update roles from a JSON definition (--file, or the MAUTIC_ROLES environment variable).'
)]
final class SyncRolesCommand extends Command
{
    public function __construct(
        private readonly RoleModel $roleModel,
        private readonly RoleRepository $roleRepository,
        private readonly CorePermissions $security,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('file', null, InputOption::VALUE_REQUIRED, 'JSON file with the role definitions');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = $input->getOption('file');
        $json = $file ? @file_get_contents($file) : getenv('MAUTIC_ROLES');
        if (false === $json || '' === trim((string) $json)) {
            $output->writeln('<error>No role definitions: pass --file or set MAUTIC_ROLES.</error>');

            return Command::FAILURE;
        }

        try {
            $roles = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $output->writeln('<error>Invalid JSON: '.$e->getMessage().'</error>');

            return Command::FAILURE;
        }

        $errors = $this->validate($roles);
        if ($errors) {
            foreach ($errors as $error) {
                $output->writeln('<error>'.$error.'</error>');
            }

            return Command::FAILURE;
        }

        foreach ($roles as $name => $definition) {
            $role = $this->roleRepository->findOneBy(['name' => $name]);
            if ($role instanceof Role && $role->isAdmin()) {
                $output->writeln(sprintf('Skipped "%s": it is an administrator role.', $name));
                continue;
            }

            $isNew = !$role instanceof Role;
            $role ??= (new Role())->setName($name);
            $role->setDescription($definition['description'] ?? null);
            $role->setIsAdmin(false);
            $this->roleModel->setRolePermissions($role, $definition['permissions']);
            $this->roleModel->saveEntity($role);

            $output->writeln(sprintf('%s role "%s" (ID %d).', $isNew ? 'Created' : 'Updated', $name, $role->getId()));
        }

        return Command::SUCCESS;
    }

    /**
     * @return string[]
     */
    private function validate(mixed $roles): array
    {
        if (!is_array($roles) || array_is_list($roles)) {
            return ['The definition must be an object keyed by role name.'];
        }

        $errors = [];
        foreach ($roles as $name => $definition) {
            if (!is_array($definition['permissions'] ?? null)) {
                $errors[] = sprintf('Role "%s" has no permissions object.', $name);
                continue;
            }

            foreach ($definition['permissions'] as $permission => $levels) {
                if (!is_array($levels)) {
                    $errors[] = sprintf('Role "%s": %s must list its levels.', $name, $permission);
                    continue;
                }

                foreach ($levels as $level) {
                    if (!$this->security->checkPermissionExists($permission.':'.$level)) {
                        $errors[] = sprintf('Role "%s": unknown permission %s:%s.', $name, $permission, $level);
                    }
                }
            }
        }

        return $errors;
    }
}
