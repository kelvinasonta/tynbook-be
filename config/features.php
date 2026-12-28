<?php

return [
    'auth_login' => (bool) env('FEATURE_AUTH_LOGIN', true),
    'auth_register' => (bool) env('FEATURE_AUTH_REGISTER', true),
    'auth_social' => (bool) env('FEATURE_AUTH_SOCIAL', false),


    'invoicing' => (bool) env('FEATURE_INVOICING', true),
    'payments' => (bool) env('FEATURE_PAYMENTS', true),
    'customers' => (bool) env('FEATURE_CUSTOMERS', true),
    'documents' => (bool) env('FEATURE_DOCUMENTS', false),
    'notifications' => (bool) env('FEATURE_NOTIFICATIONS', false),
    'copilot' => (bool) env('FEATURE_COPILOT', false),
    'subscription' => (bool) env('FEATURE_SUBSCRIPTION', false),

    'finance' => (bool) env('FEATURE_FINANCE', false),
    'operations' => (bool) env('FEATURE_OPERATIONS', false),
    'inventory' => (bool) env('FEATURE_INVENTORY', false),
    'crm' => (bool) env('FEATURE_CRM', false),
    'payroll' => (bool) env('FEATURE_PAYROLL', false),
    'projects' => (bool) env('FEATURE_PROJECTS', false),
    'workflows' => (bool) env('FEATURE_WORKFLOWS', false),
    'bi' => (bool) env('FEATURE_BI', false),
];
