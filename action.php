<?php

use dokuwiki\Extension\ActionPlugin;
use dokuwiki\Extension\EventHandler;
use dokuwiki\Extension\Event;

class action_plugin_pdfmath extends ActionPlugin
{
    private const SCALE = 4; // must match script.js

    public function register(EventHandler $controller)
    {
        $controller->register_hook('DOKUWIKI_STARTED', 'AFTER', $this, 'addJsInfo');
        $controller->register_hook('AJAX_CALL_UNKNOWN', 'BEFORE', $this, 'handleAjax');
        $controller->register_hook('PARSER_CACHE_USE', 'BEFORE', $this, 'addCacheDependency');
        $controller->register_hook('RENDERER_CONTENT_POSTPROCESS', 'AFTER', $this, 'handlePostprocess');
        $controller->register_hook('PARSER_WIKITEXT_PREPROCESS', 'BEFORE', $this, 'resetCaptionCounters');
    }

    public function addJsInfo(Event $event)
    {
        global $JSINFO, $ID;
        if (auth_quickaclcheck($ID) < AUTH_EDIT) return;
        $JSINFO['pdfmath'] = 1;
        $JSINFO['pdfmath_sectok'] = getSecurityToken();
    }

    // Rebuild cached PDF renderings whenever a new formula image arrives
  public function addCacheDependency(Event $event)
    {
        if ($event->data->mode !== 'dw2pdf') return;
        $event->data->depends['files'][] = $this->stampFile();
        $event->data->depends['purge'] = true;
    
        // Drop labels left over from the previously exported page
        global $caption_count;
        $caption_count = [];
    }

    public function handleAjax(Event $event)
    {
        if (!in_array($event->data, ['pdfmath_missing', 'pdfmath_store'], true)) return;
        $event->preventDefault();
        $event->stopPropagation();

        global $INPUT;
        $id = cleanID($INPUT->str('id'));
        if (!checkSecurityToken() || auth_quickaclcheck($id) < AUTH_EDIT) {
            http_status(403);
            return;
        }
        header('Content-Type: application/json');

        if ($event->data === 'pdfmath_missing') {
            $missing = [];
            foreach ((array)json_decode($INPUT->str('formulas'), true) as $i => $f) {
                if (isset($f['tex']) && !file_exists($this->imageFile((string)$f['tex'], !empty($f['display'])))) {
                    $missing[] = $i;
                }
            }
            echo json_encode($missing);
            return;
        }

        $tex = $INPUT->str('tex');
        $prefix = 'data:image/png;base64,';
        $data = $INPUT->str('png');
        $png = strpos($data, $prefix) === 0 ? base64_decode(substr($data, strlen($prefix)), true) : false;
        $info = $png ? getimagesizefromstring($png) : false;
        if ($tex === '' || strlen($tex) > 10000 || !$png || strlen($png) > 2 * 1024 * 1024
            || !$info || $info[2] !== IMAGETYPE_PNG) {
            http_status(400);
            return;
        }
        io_saveFile($this->imageFile($tex, $INPUT->int('display') === 1), $png);
        io_saveFile($this->stampFile(), (string)time());
        echo json_encode(true);
    }

    public function handlePostprocess(Event $event)
    {
        // Only touch PDF output; xhtml output is cached and shown in the wiki
        if ($event->data[0] !== 'dw2pdf') return;

        $parts = preg_split('#(<pre\b.*?</pre>|<code\b.*?</code>)#s', $event->data[1], -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) $parts[$i] = $this->replaceMath($part);
        }
        $event->data[1] = implode('', $parts);
    }
    
    public function resetCaptionCounters(Event $event)
    {
        global $caption_count;
        $caption_count = [];
    
        $plugin = plugin_load('syntax', 'latexcaption_caption');
        if (!$plugin) return;
    
        // latexcaption's counters are private and its single instance is shared by every page parsed in a request
        \Closure::bind(function () {
            $this->caption_count = [];
            $this->_counts = [];
            $this->_type = '';
            $this->_incaption = false;
            $this->_nested = false;
        }, $plugin, get_class($plugin))();
    }

    private function replaceMath(string $html): string
    {
        $re = '/\$\$(.+?)\$\$'
            . '|\\\\\[(.+?)\\\\\]'
            . '|\\\\begin\{(\w+\*?)\}.*?\\\\end\{\3\}'
            . '|\\\\\((.+?)\\\\\)'
            . '|(?<!\\\\)\$([^$\n]+?)\$'
            . '|\\\\(?:eq)?ref\{[^}]+\}/s';

        return preg_replace_callback($re, function ($m) {
            if ($m[1] !== null)     { $tex = $m[1]; $display = true; }
            elseif ($m[2] !== null) { $tex = $m[2]; $display = true; }
            elseif ($m[3] !== null) { $tex = $m[0]; $display = true; }
            elseif ($m[4] !== null) { $tex = $m[4]; $display = false; }
            elseif ($m[5] !== null) { $tex = $m[5]; $display = false; }
            else                    { $tex = $m[0]; $display = false; }

            $file = $this->imageFile(html_entity_decode($tex, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $display);
            if (!file_exists($file)) return $m[0];

            [$w, $h] = getimagesize($file);
            $style = sprintf('width:%.2fmm; height:%.2fmm;', $w / self::SCALE / 96 * 25.4, $h / self::SCALE / 96 * 25.4);
            $img = '<img src="' . hsc($file) . '" style="' . $style . ($display ? '' : ' vertical-align:middle;') . '" />';

            $plain = html_entity_decode($tex, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($display) {
                preg_match_all('/\\\\label\{([^}]+)\}/', $plain, $labels);
                $anchors = '';
                foreach ($labels[1] as $label) {
                    $anchors .= '<a name="pdfmath_' . md5(trim($label)) . '"></a>';
                }
                return '<div style="text-align:center; margin:0.6em 0;">' . $anchors . $img . '</div>';
            }
            if (preg_match('/^\\\\(?:eq)?ref\{([^}]+)\}$/', trim($plain), $ref)) {
                return '<a href="#pdfmath_' . md5(trim($ref[1])) . '">' . $img . '</a>';
            }
            return $img;
        }, $html, -1, $count, PREG_UNMATCHED_AS_NULL);
    }

    private function imageFile(string $tex, bool $display): string
    {
        global $conf;
        $norm = preg_replace('/\s+/', ' ', trim($tex));
        return $conf['metadir'] . '/_pdfmath/' . sha1(($display ? 'D' : 'I') . $norm) . '.png';
    }

    private function stampFile(): string
    {
        global $conf;
        return $conf['metadir'] . '/_pdfmath/_stamp';
    }
}