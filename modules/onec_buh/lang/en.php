<?php
declare(strict_types=1);
return [
    'onec_buh.module.name' => '1C: Accounting',
    'onec_buh.module.description' => 'Field map of 1C:Accounting for the 1C hub: cash and bank documents into the ledger. DRAFT.',
    'onec_buh.module.summary' => 'Enable together with the 1C hub (onec) to bring expense documents from accounting into the ledger. Expense cash orders are on by default; bank and income documents are off, because the same money may already arrive from the medical system or the banks module — choose one source per money flow. No clients, staff or payment purposes are requested. Draft: names are not checked against a real base yet.',
    'onec_buh.module.offer' => '1C: Accounting',
    'onec_buh.module.pitch' => 'Cash and bank documents land in money tracking',
];
