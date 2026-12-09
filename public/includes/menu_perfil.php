<a href="<?= htmlspecialchars($basePath . '/perfil.php', ENT_QUOTES, 'UTF-8') ?>" role="menuitem">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/>
        <circle cx="12" cy="7" r="4"/>
    </svg>
    Meu perfil
</a>
<?php if (($_SESSION['auth_user']['perfil'] ?? '') !== 'admin'): ?>
<a href="<?= htmlspecialchars($basePath . '/escolher_perfil.php', ENT_QUOTES, 'UTF-8') ?>" role="menuitem">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none"
         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
        <path d="M16 3l4 4-4 4"/>
        <path d="M20 7H4"/>
        <path d="M8 21l-4-4 4-4"/>
        <path d="M4 17h16"/>
    </svg>
    Trocar perfil
</a>
<?php endif; ?>
