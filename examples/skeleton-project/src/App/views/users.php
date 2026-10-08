<?php declare(strict_types=1); ?>
<!-- users.php — لیست کاربران -->
<?php if (!empty($notice)): ?>
  <div class="notice"><?= e($notice) ?></div>
<?php endif; ?>
<?php if (!empty($users)): ?>
<table>
  <tr><th>#</th><th>نام</th><th>ایمیل</th><th>وضعیت</th></tr>
  <?php foreach ($users as $user): ?>
  <tr>
    <td><?= e($user->id) ?></td>
    <td><a href="/users/<?= e($user->id) ?>"><?= e($user->name) ?></a></td>
    <td><?= e($user->email) ?></td>
    <td><span class="badge"><?= e($user->status->value) ?></span></td>
  </tr>
  <?php endforeach; ?>
</table>
<?php elseif (empty($notice)): ?>
<p>کاربر فعالی ثبت نشده است.</p>
<?php endif; ?>
