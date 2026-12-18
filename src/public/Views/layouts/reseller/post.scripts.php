<?php

/**
 * post.scripts.php — funciones JS submitForm() / callbackForm()
 *
 * Se incluye desde el footer (include).
 * Emite un bloque <script> con el envío del formulario y el manejo de errores
 * para cada página reseller (edit_profile, line, mag, enigma, ticket, user).
 *
 * Dependencias (disponibles vía bootstrap):
 *   - getPageName()              → página actual
 *   - get_defined_constants()    → códigos de error STATUS_*
 *   - SettingsManager::getAll()  → ajustes (pass_length)
 *   - $rPermissions              → longitudes mínimas de login/contraseña
 *
 * @see src/reseller/post.php  (POST handler — se invoca directamente vía nginx)
 */

$_PAGE = getPageName();
$_ERRORS = array();

foreach (get_defined_constants(true)['user'] as $rKey => $rValue) {
    if (substr($rKey, 0, 7) != 'STATUS_') {
    } else {
        $_ERRORS[intval($rValue)] = $rKey;
    }
}
?>
<script>
var rCurrentPage = "<?php echo $_PAGE; ?>";
var rErrors = <?php echo json_encode($_ERRORS); ?>;
<?php if ($_PAGE == 'line'): ?>
// Popup post-creación: plantilla + URL para el texto de credenciales (misma lógica que el botón Copy Data de la tabla)
var rCopyTemplate = <?= json_encode((SettingsManager::getAll()['line_copy_template'] ?? '') ?: LINE_COPY_TEMPLATE_DEFAULT) ?>;
<?php
$rCopyServerInfo = ServerRepository::getAll()[SERVER_ID];
$rCopyURL = (empty($rUserInfo['reseller_dns']) ? rtrim($rCopyServerInfo['site_url'], '/') : (SettingsManager::getAll()['reseller_ssl_domain'] && $rCopyServerInfo['enable_https'] ? 'https://' . $rUserInfo['reseller_dns'] . ':' . intval($rCopyServerInfo['https_broadcast_port']) : 'http://' . $rUserInfo['reseller_dns'] . ':' . intval($rCopyServerInfo['http_broadcast_port'])));
?>
var rCopyServerURL = <?= json_encode(rtrim($rCopyURL, '/') . '/') ?>;
<?php endif; ?>
function submitForm(rType, rData, rCallback=callbackForm) {
    $.ajax({
        type: "POST",
        url: "post.php?action=" + encodeURIComponent(rType),
        data: rData,
        processData: false,
        contentType: false,
        success: function(rReturn) {
            try {
                var rJSON = $.parseJSON(rReturn);
            } catch (e) {
                var rJSON = {"status": 0, "result": false};
            }
            rCallback(rJSON);
        }
    });
}
function callbackForm(rData) {
    if (rData.location) {
        if (rData.line) {
            try {
                showLineCredentialsModal(rData.line, rData.location);
            } catch (rError) {
                console.error("Line Created popup failed:", rError);
                navigate(rData.location);
            }
            return;
        }
        if (rData.reload) {
            window.location.href = rData.location;
        } else {
            navigate(rData.location);
        }
    } else {
        $(':input[type="submit"]').prop('disabled', false);

        switch (window.rCurrentPage) {
            case "edit_profile":
                switch (window.rErrors[rData.status]) {
                    case "STATUS_INVALID_EMAIL":
                        showError("Please enter a valid email address.");
                        break;

                    case "STATUS_INVALID_PASSWORD":
                        showError("Your password must be at least <?php echo SettingsManager::getAll()['pass_length']; ?> characters long.");
                        break;

                    default:
                        showError("An error occured while processing your request.");
                        break;
                }
                break;

            case "mag":
            case "enigma":
                switch (window.rErrors[rData.status]) {
                    case "STATUS_INVALID_TYPE":
                        showError("This package is not supported.");
                        break;

                    case "STATUS_NO_TRIALS":
                        showError("You cannot generate trials at this time.");
                        break;

                    case "STATUS_INSUFFICIENT_CREDITS":
                        showError("You do not have enough credits to make this purchase.");
                        break;

                    case "STATUS_INVALID_PACKAGE":
                        showError("Please select a valid package.");
                        break;

                    case "STATUS_INVALID_MAC":
                        showError("Please enter a valid MAC address.");
                        break;

                    case "STATUS_EXISTS_MAC":
                        showError("The MAC address you entered is already in use.");
                        break;

                    default:
                        showError("An error occured while processing your request.");
                        break;
                }
                break;

            case "ticket":
                switch (window.rErrors[rData.status]) {
                    case "STATUS_INVALID_DATA":
                        showError("Please ensure you enter both a title and message.");
                        break;

                    default:
                        showError("An error occured while processing your request.");
                        break;
                }
                break;

            case "line":
                switch (window.rErrors[rData.status]) {
                    case "STATUS_INVALID_TYPE":
                        showError("This package is not supported.");
                        break;

                    case "STATUS_NO_TRIALS":
                        showError("You cannot generate trials at this time.");
                        break;

                    case "STATUS_INSUFFICIENT_CREDITS":
                        showError("You do not have enough credits to make this purchase.");
                        break;

                    case "STATUS_INVALID_PACKAGE":
                        showError("Please select a valid package.");
                        break;

                    case "STATUS_INVALID_USERNAME":
                        showError("Username is too short! It must be at least <?php echo $rPermissions['minimum_username_length']; ?> characters long.");
                        break;

                    case "STATUS_INVALID_PASSWORD":
                        showError("Password is too short! It must be at least <?php echo $rPermissions['minimum_password_length']; ?> characters long.");
                        break;

                    case "STATUS_EXISTS_USERNAME":
                        showError("The username you selected already exists. Please use another.");
                        break;

                    default:
                        showError("An error occured while processing your request.");
                        break;
                }
                break;

            case "user":
                switch (window.rErrors[rData.status]) {
                    case "STATUS_INVALID_PASSWORD":
                        showError("Password is too short! It must be at least <?php echo $rPermissions['minimum_password_length']; ?> characters long.");
                        break;

                    case "STATUS_INVALID_USERNAME":
                        showError("Username is too short! It must be at least <?php echo $rPermissions['minimum_username_length']; ?> characters long.");
                        break;

                    case "STATUS_INSUFFICIENT_CREDITS":
                        showError("You do not have enough credits to make this purchase.");
                        break;

                    case "STATUS_INVALID_SUBRESELLER":
                        showError("You are not set up to create subresellers. Please open a ticket.");
                        break;

                    case "STATUS_EXISTS_USERNAME":
                        showError("The username you selected already exists. Please use another.");
                        break;

                    default:
                        showError("An error occured while processing your request.");
                        break;
                }
                break;

            default:
                showError("An error occured while processing your request.");
                break;
        }
    }
}
function buildLineCopyText(rUsername, rPassword, rExpTimestamp) {
    var rM3UURL = window.rCopyServerURL + "get.php?username=" + encodeURIComponent(rUsername) + "&password=" + encodeURIComponent(rPassword) + "&type=m3u_plus&output=ts";
    var rExpDate = rExpTimestamp ? new Date(rExpTimestamp * 1000).toLocaleDateString('es-UY') : 'Sin vencimiento';
    return window.rCopyTemplate
        .split("{USERNAME}").join(rUsername)
        .split("{PASSWORD}").join(rPassword)
        .split("{SERVER_URL}").join(window.rCopyServerURL)
        .split("{M3U_URL}").join(rM3UURL)
        .split("{EXPDATE}").join(rExpDate);
}
function copyLineTextFallback(rText) {
    var rTA = document.createElement("textarea");
    rTA.value = rText;
    rTA.style.position = "fixed";
    rTA.style.opacity = "0";
    document.body.appendChild(rTA);
    rTA.select();
    document.execCommand("copy");
    document.body.removeChild(rTA);
    $.toast("Line data copied to clipboard.");
}
function showLineCredentialsModal(rLine, rLocation) {
    var rText = buildLineCopyText(rLine.username, rLine.password, rLine.exp_date);
    var rModalHTML = '<div class="modal fade" id="lineCreatedModal" tabindex="-1" role="dialog" data-backdrop="static" data-keyboard="false">' +
        '<div class="modal-dialog modal-lg" role="document">' +
        '<div class="modal-content">' +
        '<div class="modal-header"><h5 class="modal-title"><i class="mdi mdi-check-circle-outline text-success mr-1"></i>Line Created</h5></div>' +
        '<div class="modal-body">' +
        '<p class="text-muted mb-2">Copy the line data below to send it to your client:</p>' +
        '<pre id="lineCreatedData" class="bg-light p-3 rounded border" style="white-space:pre-wrap;word-break:break-all;max-height:300px;overflow-y:auto;margin-bottom:0;">' + $("<div/>").text(rText).html() + '</pre>' +
        '</div>' +
        '<div class="modal-footer">' +
        '<button type="button" class="btn btn-secondary" data-dismiss="modal">Close</button>' +
        '<button type="button" class="btn btn-primary" id="lineCreatedCopy"><i class="mdi mdi-content-copy mr-1"></i>Copy Data</button>' +
        '</div>' +
        '</div>' +
        '</div>' +
        '</div>';
    var rModal = $(rModalHTML);
    $("body").append(rModal);
    rModal.on("hidden.bs.modal", function() {
        rModal.remove();
        if (rLocation) {
            navigate(rLocation);
        }
    });
    rModal.find("#lineCreatedCopy").on("click", function() {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(rText).then(function() {
                $.toast("Line data copied to clipboard.");
            }, function() {
                copyLineTextFallback(rText);
            });
        } else {
            copyLineTextFallback(rText);
        }
    });
    rModal.modal("show");
}
</script>
