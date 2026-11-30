<?php
defined('BASEPATH') OR exit('No direct script access allowed');

$isList = $userCatalog['action'] === 'list';
$account = $userCatalog['account'];
$form = $userCatalog['form'];
$profiles = $userCatalog['profiles'];
$isOwnAccount = $account && (string)$account['Id'] === (string)$user['Id'];
$csrfName = $this->security->get_csrf_token_name();
$csrf = $this->security->get_csrf_hash();
?>
<?php if ($userCatalog['message']): ?>
    <p class="notice" role="status"><?=html_escape($userCatalog['message'])?></p>
<?php endif ?>
<?php if ($userCatalog['error']): ?>
    <p class="notice error" role="alert"><?=html_escape($userCatalog['error'])?></p>
<?php endif ?>

<?php if ($isList): ?>
    <section class="panel">
        <p><a class="button" href="<?=base_url('users/new')?>">Nuevo usuario</a></p>
        <div class="table-wrap"><table aria-label="Usuarios activos">
            <thead><tr><th scope="col">Nombre</th><th scope="col">Usuario</th><th scope="col">Perfil</th><th scope="col">Acciones</th></tr></thead>
            <tbody>
            <?php foreach ($userCatalog['accounts'] as $row): ?>
                <tr>
                    <td><?=html_escape($row['name'])?></td>
                    <td><?=html_escape($row['username'])?></td>
                    <td><?=html_escape($profiles[$row['idprofile']] ?? 'Sin perfil')?></td>
                    <td><a class="button secondary small" href="<?=base_url('users/edit/'.$row['Id'])?>" aria-label="Editar a <?=html_escape($row['username'])?>">Editar</a></td>
                </tr>
            <?php endforeach ?>
            <?php if (!$userCatalog['accounts']): ?>
                <tr><td colspan="4">No hay cuentas activas.</td></tr>
            <?php endif ?>
            </tbody>
        </table></div>
    </section>
<?php else: ?>
    <p><a href="<?=base_url('users')?>">Volver a Usuarios</a></p>
    <section class="panel">
        <h2><?=$account ? 'Editar usuario' : 'Nuevo usuario'?></h2>
        <form method="post" action="<?=base_url($account ? 'users/edit/'.$account['Id'] : 'users/new')?>">
            <input type="hidden" name="<?=html_escape($csrfName)?>" value="<?=html_escape($csrf)?>">
            <label for="catalog-name">Nombre</label>
            <input id="catalog-name" name="name" maxlength="200" required value="<?=html_escape($form['name'])?>">
            <label for="catalog-username">Usuario</label>
            <input id="catalog-username" name="username" maxlength="200" required autocapitalize="none" spellcheck="false" value="<?=html_escape($form['username'])?>">
            <?php if ($isOwnAccount): ?>
                <p>Perfil de la cuenta <strong>Administrador</strong></p>
                <input type="hidden" name="idprofile" value="3">
            <?php else: ?>
                <label for="catalog-profile">Perfil</label>
                <select id="catalog-profile" name="idprofile" required>
                    <?php foreach ($profiles as $profileId => $profile): ?>
                        <option value="<?=$profileId?>"<?=(string)$form['idprofile'] === (string)$profileId ? ' selected' : ''?>><?=html_escape($profile)?></option>
                    <?php endforeach ?>
                </select>
            <?php endif ?>
            <label for="catalog-password"><?=$account ? 'Nueva contraseña (opcional)' : 'Contraseña'?></label>
            <input id="catalog-password" type="password" name="password" minlength="8" maxlength="72" autocomplete="new-password" <?=$account ? '' : 'required'?>>
            <button type="submit">Guardar usuario</button>
        </form>
    </section>
    <?php if ($account && !$isOwnAccount): ?>
        <section class="panel">
            <h2>Desactivar cuenta</h2>
            <form method="post" action="<?=base_url('users/deactivate/'.$account['Id'])?>">
                <input type="hidden" name="<?=html_escape($csrfName)?>" value="<?=html_escape($csrf)?>">
                <label class="check"><input type="checkbox" name="confirm" value="1" required> Confirmo que esta cuenta debe perder el acceso.</label>
                <button class="secondary" type="submit">Desactivar usuario</button>
            </form>
        </section>
    <?php endif ?>
<?php endif ?>
