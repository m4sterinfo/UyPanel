<?php
/**
 * ResellerPostController — POST form handler for reseller panel.
 *
 * Migrated from reseller/post.php.
 * Handles: edit_profile, line, mag, enigma, ticket, user.
 *
 * Called via: POST post?action=line (or via submitForm/callbackForm JS).
 *
 * @see Views/layouts/reseller/post.scripts.php (JS functions)
 */
class ResellerPostController extends BaseResellerController
{
    public function index()
    {
        session_start();
        session_write_close();

        $rAction = RequestManager::getAll()['action'] ?? '';
        $rData = RequestManager::getAll();
        unset($rData['action']);

        if (count($rData) === 0) {
            $rData = json_decode(file_get_contents('php://input'), true);
        }

        if (!$rData) {
            echo json_encode(['result' => false]);
            exit();
        }

        $rUserInfo = $GLOBALS['rUserInfo'];
        $language = $GLOBALS['language'];

        switch ($rAction) {
            case 'edit_profile':
                // El formulario del reseller no envía lang: conservar el actual
                // (setLanguage(null) es TypeError fatal y el UPDATE borraría la preferencia).
                if (!isset($rData['lang'])) {
                    $rData['lang'] = ($rUserInfo['lang'] ?? 'en');
                }

                $rReturn = ResellerAPI::editResellerProfile($rData);
                setcookie('hue', ($rData['hue'] ?? ''), time() + 315360000);
                setcookie('theme', ($rData['theme'] ?? ''), time() + 315360000);
                $language::setLanguage($rData['lang']);

                if ($rReturn['status'] == STATUS_SUCCESS) {
                    echo json_encode(['result' => true, 'location' => 'edit_profile?status=' . intval($rReturn['status']), 'status' => $rReturn['status'], 'reload' => true]);
                    exit();
                }
                echo json_encode(['result' => false, 'data' => $rReturn['data'], 'status' => $rReturn['status']]);
                exit();

            case 'line':
                $rReturn = ResellerAPI::processLine($rData);
                if ($rReturn['status'] == STATUS_SUCCESS) {
                    $rPayload = ['result' => true, 'location' => 'lines?status=' . intval($rReturn['status']), 'status' => $rReturn['status']];

                    // Solo en creación (no edit): devolver credenciales para el popup post-creación
                    if (!isset($rData['edit']) && isset($rReturn['data']['insert_id'])) {
                        $rNewLine = UserRepository::getLineById($rReturn['data']['insert_id']);
                        if ($rNewLine) {
                            $rPayload['line'] = [
                                'username' => $rNewLine['username'],
                                'password' => $rNewLine['password'],
                                'exp_date' => $rNewLine['exp_date'] ? intval($rNewLine['exp_date']) : null,
                            ];
                        }
                    }

                    echo json_encode($rPayload);
                    exit();
                }
                echo json_encode(['result' => false, 'data' => $rReturn['data'], 'status' => $rReturn['status']]);
                exit();

            case 'ticket':
                $rReturn = ResellerAPI::submitTicket($rData);
                if ($rReturn['status'] == STATUS_SUCCESS) {
                    echo json_encode(['result' => true, 'location' => 'ticket_view?id=' . intval($rReturn['data']['insert_id']) . '&status=' . intval($rReturn['status']), 'status' => $rReturn['status']]);
                    exit();
                }
                echo json_encode(['result' => false, 'data' => $rReturn['data'], 'status' => $rReturn['status']]);
                exit();

            case 'user':
                $rReturn = ResellerAPI::processUser($rData);
                if ($rReturn['status'] == STATUS_SUCCESS) {
                    echo json_encode(['result' => true, 'location' => 'users?status=' . intval($rReturn['status']), 'status' => $rReturn['status']]);
                    exit();
                }
                echo json_encode(['result' => false, 'data' => $rReturn['data'], 'status' => $rReturn['status']]);
                exit();

            case 'mark_messages_read':
                $db = $GLOBALS['db'];
                $db->query('UPDATE `users_messages` SET `read_at` = ? WHERE `user_id` = ? AND `read_at` IS NULL;', time(), $rUserInfo['id']);
                echo json_encode(['result' => true]);
                exit();

            default:
                echo json_encode(['result' => false, 'error' => 'Unknown action']);
                exit();
        }
    }
}
