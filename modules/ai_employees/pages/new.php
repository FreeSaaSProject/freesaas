<?php
declare(strict_types=1);

$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        AiEmpOps::requireManage();
        $in = AiEmpOps::input();
        $newId = AiEmpEmployees::create([
            'user_id' => $in['user_id'] ?? 0,
            'display_name' => $in['display_name'] ?? '',
            'role_title' => $in['role_title'] ?? '',
            'department' => $in['department'] ?? '',
            'timezone' => $in['timezone'] ?? 'Europe/Moscow',
            'locale' => $in['locale'] ?? 'ru',
            'persona_md' => $in['persona_md'] ?? '',
            'instructions_md' => $in['instructions_md'] ?? '',
            'disclose' => AiEmpSupport::bool($in['disclose'] ?? false),
            'allow_self_persona_edit' => AiEmpSupport::bool($in['allow_self_persona_edit'] ?? false),
            'manager_user_id' => array_key_exists('manager_user_id', $in) ? (int)$in['manager_user_id'] : (int)Auth::userId(),
        ], (int)Auth::userId());
        redirect('/ai-employees/' . $newId);
        return;
    } catch (AiEmpException $e) {
        $error = t('ai_employees.err.generic', ['code' => $e->codeName]);
    }
}

View::render('new', [
    'title' => t('ai_employees.new.title'),
    'eligible' => AiEmpEmployees::eligibleUsers(),
    'error' => $error,
    'form' => $_POST ?: [],
], 'layout', 'ai_employees');
