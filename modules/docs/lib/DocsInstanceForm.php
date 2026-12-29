<?php
declare(strict_types=1);

/** Saves the document edit form (fields `f[...]` and the optional CRM `company_id`). */
final class DocsInstanceForm
{
    /** @param array<string,mixed> $row */
    public static function hasCompanyPicker(array $row, ?array $version = null): bool
    {
        $version = $version ?? DocsDefsRepository::version((int)$row['id_version']);
        return DocsCrmUi::companyPickerAvailable(
            (string)$row['kind'],
            (string)($version['print_html'] ?? ''),
            (int)($row['id_company'] ?? 0)
        );
    }

    /**
     * Apply posted form values to an existing editable instance.
     * @param array<string,mixed> $post
     * @return bool true when anything changed
     */
    public static function save(int $id, array $post): bool
    {
        $row = DocsInstancesRepository::find($id);
        if ($row === null) {
            throw new InvalidArgumentException(t('docs.err.not_found', ['id' => $id]));
        }
        $companyChanged = false;
        if (isset($post['company_id']) && self::hasCompanyPicker($row)) {
            $companyChanged = DocsInstancesRepository::setCompany($id, DocsCrmUi::checkedCompanyId((int)$post['company_id']));
        }
        $values = is_array($post['f'] ?? null) ? $post['f'] : [];
        return DocsInstancesRepository::updateFields($id, $values, 'manual') !== [] || $companyChanged;
    }

    /**
     * For actions of other modules that submit the edit form: keep unsaved edits when allowed.
     * @param array<string,mixed> $post
     */
    public static function savePending(int $id, array $post): void
    {
        if (!Auth::can('docs.edit') || (!isset($post['company_id']) && !is_array($post['f'] ?? null))) {
            return;
        }
        $row = DocsInstancesRepository::find($id);
        if ($row === null || in_array((string)$row['status'], ['printed', 'void'], true)
            || !DocsConfig::canSeeKind((string)$row['kind'])
        ) {
            return;
        }
        self::save($id, $post);
    }
}
