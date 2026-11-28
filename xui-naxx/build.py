"""Gera a atualização sem modificar os arquivos extraídos do pacote original."""
from pathlib import Path
import hashlib
import json
import re
import shutil
import zipfile

HERE = Path(__file__).resolve().parent
ORIGINAL = HERE.parent / 'xui-original'
PAYLOAD = HERE / 'atualizacao' / 'arquivos'
EDITION = '1.15'
PACKAGE_VERSION = EDITION + '.0' if EDITION.count('.') == 1 else EDITION

def sha(data):
    return hashlib.sha256(data).hexdigest()

def build():
    translations = {}
    for source in ('pt-BR.tsv', 'permissions-pt-BR.tsv'):
        for line in (HERE / 'src' / source).read_text(encoding='utf-8').splitlines():
            key, value = line.split('\t', 1)
            if key in translations:
                raise ValueError(f'Chave repetida: {key}')
            translations[key] = value
    source_ini = (ORIGINAL / 'includes/langs/en.ini').read_text(encoding='utf-8')
    keys = re.findall(r'^([^\s=]+)\s*=\s*"', source_ini, re.M)
    missing = set(keys) - translations.keys()
    extra = translations.keys() - set(keys)
    if missing or extra:
        raise ValueError(f'Faltantes: {sorted(missing)}; extras: {sorted(extra)}')
    def quote(value):
        return value.replace('\\', '\\\\').replace('"', '\\"')
    translated = '[Language]\n' + '\n'.join(f'{key} = "{quote(translations[key])}"' for key in keys) + '\n'
    for key in keys:
        original_line = next(line for line in source_ini.splitlines() if line.startswith(key + ' ='))
        if re.findall(r'\{\w+\}|%[sd]', original_line) != re.findall(r'\{\w+\}|%[sd]', translations[key]):
            raise ValueError(f'Placeholder alterado: {key}')
    css = (HERE / 'src/naxx.css').read_text(encoding='utf-8')
    js = (HERE / 'src/naxx.js').read_text(encoding='utf-8')
    settings_translations = {}
    for line in (HERE / 'src/settings-pt-BR.tsv').read_text(encoding='utf-8').splitlines():
        key, value = line.split('\t', 1)
        if key in settings_translations:
            raise ValueError(f'Texto de configuração repetido: {key}')
        settings_translations[key] = value
    js = js.replace('/* NAXX_SETTINGS_TRANSLATIONS */', 'Object.assign(translations,' + json.dumps(settings_translations, ensure_ascii=False) + ');')
    settings_help_translations = {}
    for line in (HERE / 'src/settings-help-pt-BR.tsv').read_text(encoding='utf-8').splitlines():
        key, value = line.split('\t', 1)
        if key in settings_help_translations:
            raise ValueError(f'Ajuda de configuração repetida: {key}')
        settings_help_translations[key] = value
    js = js.replace('/* NAXX_SETTINGS_HELP_TRANSLATIONS */', 'Object.assign(settingsHelpTranslations,' + json.dumps(settings_help_translations, ensure_ascii=False) + ');')
    manifest = {'name': 'XUI NAXX', 'version': PACKAGE_VERSION, 'base_version': '1.5.12', 'language_keys': len(keys), 'files': []}
    files = {
        'includes/langs/en.ini': translated,
        'includes/langs/pt_br.ini': translated,
    }
    files['admin/naxx-importador.html'] = (HERE / 'src/naxx-importador.html').read_text(encoding='utf-8')
    files['admin/naxx-importador.php'] = (HERE / 'src/naxx-importador.php').read_text(encoding='utf-8')
    files['admin/naxx-import-url.php'] = (HERE / 'src/naxx-import-url.php').read_text(encoding='utf-8')
    files['admin/naxx-epg-sync.php'] = (HERE / 'src/naxx-epg-sync.php').read_text(encoding='utf-8')
    files['admin/naxx-update.php'] = (HERE / 'src/naxx-update.php').read_text(encoding='utf-8')
    link_edit_core = (HERE / 'src/stream-link-edit-core.php').read_text(encoding='utf-8').split('<?php', 1)[1]
    link_edit_api = (HERE / 'src/stream-link-edit-api.php').read_text(encoding='utf-8').split('<?php', 1)[1]
    files['admin/naxx-update.php'] = files['admin/naxx-update.php'].replace('/* NAXX_STREAM_LINK_EDIT_ENDPOINT */',
        "if (($_GET['feature'] ?? '') === 'stream-link-edit') {\n" + link_edit_core + "\n" + link_edit_api + "\n}\n")
    dns_edit_core = (HERE / 'src/dns-edit-core.php').read_text(encoding='utf-8').split('<?php', 1)[1]
    dns_edit_api = (HERE / 'src/dns-edit-api.php').read_text(encoding='utf-8').split('<?php', 1)[1]
    files['admin/naxx-update.php'] = files['admin/naxx-update.php'].replace('/* NAXX_DNS_EDIT_ENDPOINT */',
        "if (($_GET['feature'] ?? '') === 'dns-edit') {\n" + link_edit_core + "\n" + dns_edit_core + "\n" + dns_edit_api + "\n}\n")
    public_page_api = (HERE / 'src/public-page-api.php').read_text(encoding='utf-8').split('<?php', 1)[1]
    files['admin/naxx-update.php'] = files['admin/naxx-update.php'].replace('/* NAXX_PUBLIC_PAGE_ENDPOINT */',
        "if (($_GET['feature'] ?? '') === 'public-page') {\n" + public_page_api + "\n}\n")
    ondemand_policy = (HERE / 'src/ondemand-policy.php').read_text(encoding='utf-8').split('<?php', 1)[1]
    ondemand_api = (HERE / 'src/ondemand-api.php').read_text(encoding='utf-8').split('<?php', 1)[1]
    files['admin/naxx-update.php'] = files['admin/naxx-update.php'].replace('/* NAXX_ONDEMAND_ENDPOINT */',
        "if (($_GET['feature'] ?? '') === 'ondemand') {\n" + ondemand_policy + "\n" + ondemand_api + "\n}\n")
    cache_api=(HERE / 'src/cache-api.php').read_text(encoding='utf-8').split('<?php',1)[1]
    files['admin/naxx-update.php']=files['admin/naxx-update.php'].replace('/* NAXX_CACHE_ENDPOINT */', "if (($_GET['feature'] ?? '') === 'cache') {\n"+cache_api+"\n}\n")
    source_api=(HERE / 'src/stream-source-api.php').read_text(encoding='utf-8').split('<?php',1)[1]
    files['admin/naxx-update.php']=files['admin/naxx-update.php'].replace('/* NAXX_STREAM_SOURCE_ENDPOINT */', "if (($_GET['feature'] ?? '') === 'stream-sources') {\n"+source_api+"\n}\n")
    files['admin/naxx-update-page.php'] = (HERE / 'src/naxx-update-page.php').read_text(encoding='utf-8')
    files['admin/assets/js/naxx-update-ui.js'] = (HERE / 'src/update-ui.js').read_text(encoding='utf-8')
    files['admin/assets/css/naxx-update.css'] = (HERE / 'src/update.css').read_text(encoding='utf-8')
    for source in ('naxx-mark.svg', 'naxx-favicon.svg'):
        files['admin/assets/images/' + source] = (HERE / 'src' / source).read_text(encoding='utf-8')
    files['admin/assets/js/naxx-native-importer.js'] = (HERE / 'src/native-importer.js').read_text(encoding='utf-8')
    files['admin/assets/css/naxx-importer.css'] = (HERE / 'src/importer.css').read_text(encoding='utf-8')
    for source in ('importer.js', 'importer-ui.js', 'importer-worker.js'):
        files['admin/assets/js/naxx-' + source] = (HERE / 'src' / source).read_text(encoding='utf-8')
    # Cada mudança recebe uma URL nova para evitar assets antigos em cache.
    worker_key = 'admin/assets/js/naxx-importer-worker.js'
    files[worker_key] = re.sub(r'importer\.js\?v=1\.5\.14-\d+', 'importer.js?v=' + sha(files['admin/assets/js/naxx-importer.js'].encode())[:12], files[worker_key])
    native_key = 'admin/assets/js/naxx-native-importer.js'
    files[native_key] = re.sub(r'naxx-importer-worker\.js\?v=1\.5\.14-\d+', 'naxx-importer-worker.js?v=' + sha(files[worker_key].encode())[:12], files[native_key])
    for relative in ('assets/css/naxx-importer.css', 'assets/js/naxx-importer.js', 'assets/js/naxx-importer-ui.js', 'assets/js/naxx-native-importer.js'):
        files['admin/naxx-importador.php'] = files['admin/naxx-importador.php'].replace(relative + '?v=1.5.14-4', relative + '?v=' + sha(files['admin/' + relative].encode())[:12])
    for name in ('app.css', 'app.dark.css'):
        original = (ORIGINAL / 'admin/assets/css' / name).read_text(encoding='utf-8')
        original = re.sub(r'^@import url\(https://fonts.googleapis.com[^\n]+\n', '', original)
        files['admin/assets/css/' + name] = original + '\n' + css + ('\n' + (HERE / 'src/naxx-light.css').read_text(encoding='utf-8') if name == 'app.css' else '')
    files['admin/assets/css/naxx-overlay.css'] = css
    files['admin/assets/css/naxx-overlay.light.css'] = css + '\n' + (HERE / 'src/naxx-light.css').read_text(encoding='utf-8')
    original_js = (ORIGINAL / 'admin/assets/js/app.min.js').read_text(encoding='utf-8')
    original_js = original_js.replace('    $("#basicwizard").bootstrapWizard()', '    if ($.fn.bootstrapWizard) { $("#basicwizard").bootstrapWizard()').replace('    $("#basicTree").jstree({', '    }\n    if ($.fn.jstree) { $("#basicTree").jstree({').replace('plugins: ["contextmenu", "dnd", "search", "state", "types", "wholerow"]\n    })', 'plugins: ["contextmenu", "dnd", "search", "state", "types", "wholerow"]\n    }) }')
    js = js.replace('/* NAXX_BRAND_ASSET_VERSION */', sha(files['admin/assets/images/naxx-favicon.svg'].encode())[:12])
    stylesheet_version = sha((css + (HERE / 'src/naxx-light.css').read_text(encoding='utf-8')).encode())[:12]
    js = js.replace('/* NAXX_STYLESHEET_VERSION */', stylesheet_version)
    files['admin/assets/js/naxx-overlay.js'] = js + '\n' + '\n'.join((HERE / 'src' / name).read_text(encoding='utf-8') for name in ('performance-ui.js','accessibility-ui.js','menu-tools.js','cache-ui.js','dashboard-ui.js','cleanup-tools.js','ondemand-ui.js','stream-page-size.js','stream-source-ui.js','bouquet-selection-ui.js','bouquet-order-ui.js','stream-mass-ui.js','public-page-ui.js','panel-translations-ui.js','playlist-download-ui.js','bulk-delete-ui.js','stream-link-edit-ui.js','dns-edit-ui.js','stream-user-agent-ui.js'))
    files['admin/assets/js/naxx-base.min.js'] = original_js
    # Loader instalado uma vez. O canal público distribui somente as melhorias próprias.
    files['admin/assets/js/app.min.js'] = '''(function(){
var current=document.currentScript,base=new URL('./',current.src),revision=Date.now().toString(36);
window.naxxAssetRevision=revision;
var paths=['naxx-overlay.js','naxx-base.min.js'];
if(document.readyState==='loading'){
 document.write(paths.map(function(name){return '<script src="'+new URL(name,base).href+'?v='+revision+'"><\\/script>';}).join(''));
}else{
 paths.forEach(function(name){var script=document.createElement('script');script.async=false;script.src=new URL(name,base).href+'?v='+revision;document.head.appendChild(script);});
}
}());
'''
    for relative, content in files.items():
        target = PAYLOAD / relative
        target.parent.mkdir(parents=True, exist_ok=True)
        data = content.encode('utf-8')
        target.write_bytes(data)
        original = ORIGINAL / relative
        manifest['files'].append({'path': relative, 'original_sha256': sha(original.read_bytes()) if original.exists() else None, 'sha256': sha(data)})
    (HERE / 'atualizacao/manifest.json').write_text(json.dumps(manifest, indent=2, ensure_ascii=False), encoding='utf-8')
    assets = HERE / 'previa/assets'
    assets.mkdir(parents=True, exist_ok=True)
    shutil.copy2(ORIGINAL / 'admin/assets/css/bootstrap.css', assets / 'bootstrap.css')
    for name in ('app.css','app.dark.css'):
        (assets / name).write_text(files['admin/assets/css/'+name],encoding='utf-8')
    (assets / 'naxx.js').write_text(files['admin/assets/js/naxx-overlay.js'],encoding='utf-8')
    shutil.copy2(HERE / 'src/importer.css', assets / 'importer.css')
    for source in ('importer.js', 'importer-ui.js', 'importer-worker.js'):
        shutil.copy2(HERE / 'src' / source, assets / source)
    (HERE / 'previa/images').mkdir(parents=True, exist_ok=True)
    (HERE / 'previa/assets/images').mkdir(parents=True, exist_ok=True)
    shutil.copy2(HERE / 'src/naxx-mark.svg', HERE / 'previa/images/naxx-mark.svg')
    shutil.copy2(HERE / 'src/naxx-favicon.svg', HERE / 'previa/assets/favicon.svg')
    shutil.copy2(HERE / 'src/naxx-favicon.svg', HERE / 'previa/assets/images/naxx-favicon.svg')
    # Pacote leve da atualização; o ZIP original permanece intacto.
    with zipfile.ZipFile(HERE / ('XUI-NAXX-' + EDITION + '-atualizacao.zip'), 'w', zipfile.ZIP_DEFLATED) as archive:
        for relative in ('atualizacao/aplicar.py', 'atualizacao/manifest.json'):
            archive.write(HERE / relative, relative)
        for entry in manifest['files']:
            relative = 'atualizacao/arquivos/' + entry['path']
            archive.write(HERE / relative, relative)
        # O guia do laboratório contém endereços privados e nunca é distribuído.
        archive.writestr('LEIA-ME.md', '# Xui Naxx ' + EDITION + ' — atualização\n\n'
            'Compatível com a base XUI 1.5.12. Extraia o pacote e execute no servidor:\n\n'
            '```bash\nsudo python3 atualizacao/aplicar.py --check\nsudo python3 atualizacao/aplicar.py\n```\n\n'
            'O aplicador valida os arquivos e cria backup. Recarregue o painel após aplicar.\n\n'
            'NAXX Automático: edite um canal cadastrado, escolha os servidores sob demanda e '
            'selecione NAXX Automático no campo de baixa latência. A análise ocorre ao salvar.\n\n'
            'Documentação: https://github.com/victorbrum33/Xui-Naxx/blob/main/NAXX-AUTOMATICO.md\n')
    print(f'Gerado: {len(keys)} traduções, {len(files)} arquivos de atualização.')

if __name__ == '__main__':
    build()
