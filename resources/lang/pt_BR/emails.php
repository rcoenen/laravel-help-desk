<?php

return [
    'inbound' => [
        'processed' => 'E-mail recebido processado com sucesso.',
        'failed' => 'Falha ao processar e-mail recebido.',
        'ignored' => 'E-mail recebido ignorado.',
        'auto_reply' => 'Resposta automática, não adicionada a um chamado.',
        'duplicate' => 'E-mail duplicado detectado, ignorando.',
        'no_sender' => 'Não foi possível determinar o endereço de e-mail do remetente.',
        'no_user' => 'Nenhum usuário encontrado para o endereço de e-mail :email.',
        'ticket_created' => 'Novo chamado criado a partir do e-mail.',
        'comment_added' => 'Comentário adicionado ao chamado a partir do e-mail.',
        'attachment_type_refused' => 'O anexo ":name" não foi mantido: este tipo de arquivo não é permitido.',
        'attachment_size_refused' => 'O anexo ":name" não foi mantido: o arquivo é muito grande.',
        'over_limit' => 'Este remetente atingiu o limite diário de novos chamados.',
        'related_ticket' => 'Este e-mail parece pertencer ao chamado :reference, mas não foi aceito como resposta a ele.',
        'sender_not_verified' => 'O remetente deste e-mail não pôde ser verificado. O endereço pode ser falso.',
        'no_fallback_department' => 'Nenhum departamento corresponde ao padrão configurado ":slug".',
    ],

    'threading' => [
        'matched_by_header' => 'Vinculado ao chamado via cabeçalho de e-mail.',
        'matched_by_reference' => 'Vinculado ao chamado via referência no assunto.',
        'no_match' => 'Nenhum chamado existente encontrado, criando novo chamado.',
    ],

    'channels' => [
        'imap' => 'IMAP',
        'mailgun' => 'Mailgun',
        'sendgrid' => 'SendGrid',
    ],

    'errors' => [
        'driver_not_installed' => 'O driver :driver requer o pacote :package. Instale-o via: composer require :package',
        'connection_failed' => 'Falha ao conectar ao servidor de e-mail: :error',
        'invalid_signature' => 'Assinatura de webhook inválida.',
        'channel_not_found' => 'Canal de e-mail não encontrado.',
        'channel_inactive' => 'O canal de e-mail não está ativo.',
        'processing_error' => 'Erro ao processar e-mail: :error',
    ],
];
