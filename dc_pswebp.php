<?php
if (!defined('_PS_VERSION_')) { exit; }

class Dc_pswebp extends Module{
    private $cacheDir;
    private $cacheUrl;

    public function __construct(){
        $this->name = 'dc_pswebp';
        $this->tab = 'front_office_features';
        $this->version = '2.0.0'; 
        $this->author = 'Design Cart';
        $this->need_instance = 0;

        parent::__construct();

        $this->displayName = 'DC WebP for PrestaShop';
        $this->description = 'Converts all JPG/PNG to WebP on first display (universal method).';

        $this->cacheDir = _PS_MODULE_DIR_ . $this->name . '/cache/';
        $this->cacheUrl = __PS_BASE_URI__ . 'modules/' . $this->name . '/cache/';
    }

    public function install(){
        if (!parent::install()) {
            return false;
        }

        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0755, true);
        }

        if (Configuration::get('DC_WEBP_QUALITY') === false) {
            Configuration::updateValue('DC_WEBP_QUALITY', 85);
        }

        return $this->registerHook('actionOutputHTMLBefore');
    }

    public function uninstall(){
        Configuration::deleteByName('DC_WEBP_QUALITY');
        return parent::uninstall();
    }

    public function getContent(){
        $output = '';

        if (Tools::isSubmit('submitDcWebp')) {
            $q = (int)Tools::getValue('DC_WEBP_QUALITY');
            if ($q < 1 || $q > 100) {
                $q = 85;
            }
            Configuration::updateValue('DC_WEBP_QUALITY', $q);
            $output .= $this->displayConfirmation($this->l('Settings updated.'));
        }

        if (Tools::isSubmit('clear_webp_cache')) {
            $this->clearWebpCache();
            $output .= $this->displayConfirmation($this->l('WebP cache cleared.'));
        }

        $output .= $this->renderForm();
        $output .= $this->renderClearCacheForm();

        return $output;
    }

    protected function renderForm(){
        $defaultLang = (int)Configuration::get('PS_LANG_DEFAULT');

        $fields_form = [
            'form' => [
                'legend' => [
                    'title' => $this->l('DC WebP settings'),
                    'icon'  => 'icon-picture',
                ],
                'input' => [
                    [
                        'type'  => 'text',
                        'label' => $this->l('WebP quality (%)'),
                        'name'  => 'DC_WEBP_QUALITY',
                        'class' => 'fixed-width-sm',
                        'desc'  => $this->l('Value between 1 and 100. Recommended: 80–90.'),
                    ],
                ],
                'submit' => [
                    'title' => $this->l('Save'),
                    'name'  => 'submitDcWebp',
                ],
            ],
        ];

        $helper = new HelperForm();
        $helper->module          = $this;
        $helper->name_controller = $this->name;
        $helper->token           = Tools::getAdminTokenLite('AdminModules');
        $helper->currentIndex    = AdminController::$currentIndex . '&configure=' . $this->name;
        $helper->default_form_language = $defaultLang;
        $helper->allow_employee_form_lang = $defaultLang;
        $helper->title           = $this->displayName;
        $helper->show_toolbar    = false;
        $helper->toolbar_scroll  = false;
        $helper->submit_action   = 'submitDcWebp';

        $helper->fields_value['DC_WEBP_QUALITY'] = (int)Configuration::get('DC_WEBP_QUALITY', 85);

        return $helper->generateForm([$fields_form]);
    }

    protected function renderClearCacheForm(){
        $token = Tools::getAdminTokenLite('AdminModules');
        $action = AdminController::$currentIndex . '&configure=' . $this->name . '&token=' . $token;

        return '
        <div class="panel">
            <h3><i class="icon-trash"></i> ' . $this->l('WebP cache') . '</h3>
            <form method="post" action="' . htmlspecialchars($action, ENT_QUOTES, 'UTF-8') . '">
                <button type="submit" name="clear_webp_cache" class="btn btn-default">
                    <i class="icon-trash"></i> ' . $this->l('Clear WebP cache') . '
                </button>
            </form>
        </div>';
    }

    private function clearWebpCache(){
        if (!is_dir($this->cacheDir)) {
            return;
        }

        foreach (glob($this->cacheDir . '*.webp') as $file) {
            @unlink($file);
        }
        foreach (glob($this->cacheDir . '*.tmp') as $file) {
            @unlink($file);
        }
    }

    public function hookActionOutputHTMLBefore(&$params){
        if (empty($params['html'])) {
            return;
        }

        if (!function_exists('imagewebp')) {
            return; 
        }

        $html = &$params['html'];

        $pattern = '/(<img[^>]+src=["\'])([^"\']+\.(?:jpe?g|png))(?:\?[^"\']*)?(["\'][^>]*>)/i';

        $html = preg_replace_callback($pattern, function ($m) {
            return $this->processImage($m);
        }, $html);

        return $html;
    }

    private function processImage($m){
        $prefix = $m[1];
        $src    = $m[2];
        $suffix = $m[3];

        if ($this->isExternal($src)) {
            return $m[0];
        }

        $hash    = md5($src);
        $destAbs = $this->cacheDir . $hash . '.webp';
        $destUrl = $this->cacheUrl . $hash . '.webp';

        if (file_exists($destAbs)) {
            return $prefix . $destUrl . $suffix;
        }

        $data = $this->fetchImage($src);
        if (!$data) {
            return $m[0];
        }

        $tmp = $this->cacheDir . $hash . '.tmp';
        @file_put_contents($tmp, $data);

        $this->convertFileToWebp($tmp, $destAbs);

        @unlink($tmp);

        if (file_exists($destAbs)) {
            return $prefix . $destUrl . $suffix;
        }

        return $m[0];
    }

    private function isExternal($url){
        if (!preg_match('#^https?://#i', $url)) {
            return false;
        }

        $host = parse_url($url, PHP_URL_HOST);
        $shop = parse_url($this->context->link->getBaseLink(), PHP_URL_HOST);

        return $host && $shop && strcasecmp($host, $shop) !== 0;
    }

    private function fetchImage($url){
        if (strpos($url, 'http') !== 0) {
            $base = rtrim($this->context->link->getBaseLink(), '/');
            $url  = $base . '/' . ltrim($url, '/');
        }

        return @file_get_contents($url);
    }

    private function convertFileToWebp($src, $dest){
        $info = @getimagesize($src);
        if (!$info) {
            return false;
        }

        $type = $info[2];
        $ext  = strtolower(image_type_to_extension($type, false));

        switch ($ext) {
            case 'jpeg':
            case 'jpg':
                $img = @imagecreatefromjpeg($src);
                break;

            case 'png':
                $img = @imagecreatefrompng($src);
                if ($img instanceof \GdImage) {
                    @imagepalettetotruecolor($img);
                    @imagealphablending($img, true);
                    @imagesavealpha($img, true);
                }
                break;

            default:
                return false;
        }

        if (!$img instanceof \GdImage) {
            return false;
        }

        $quality = (int)Configuration::get('DC_WEBP_QUALITY', 85);
        if ($quality < 1 || $quality > 100) {
            $quality = 85;
        }

        $ok = @imagewebp($img, $dest, $quality);
        @imagedestroy($img);

        return $ok;
    }
}
