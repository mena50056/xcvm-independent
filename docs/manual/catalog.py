"""Discover documented application surfaces without running application code."""
from __future__ import annotations
import hashlib,json,pathlib,re,subprocess

SCOPES=('admin','reseller','player','player_v2')
ROUTE=re.compile(r"\$router->(get|post|any|api)\(\s*['\"]([^'\"]+)['\"]\s*,\s*\[\s*([\\\w]+)::class\s*,\s*['\"]([^'\"]+)['\"]",re.M)
ROOTS=('panel/src/','runtime/','hosted-ui/','deployment/','native/')
EXTENSIONS={'.php','.py','.go','.c','.h','.patch','.mk','.js','.mjs','.cjs','.ts','.tsx','.jsx','.vue','.svelte','.css','.html','.json','.ini','.sql','.sh','.service','.timer','.svg','.conf','.toml','.yaml','.yml','.mod','.sum'}
EXCLUDED_PARTS={'vendor','node_modules','__pycache__','libs','fonts','dist','third_party'}

def git_root(root:pathlib.Path)->pathlib.Path:
    if (root/'.git').exists():return root
    if (root/'github-ready/.git').exists():return root/'github-ready'
    raise ValueError('A Git checkout or the project primary source is required')

def git_files(root:pathlib.Path)->list[str]:
    return subprocess.check_output(['git','-C',str(git_root(root)),'ls-files','-z'],text=True).split('\0')[:-1]

def source_files(root:pathlib.Path)->list[str]:
    result=[];indexed=git_root(root)
    for name in git_files(root):
        path=pathlib.PurePosixPath(name)
        # Generated runtime projections have their own exact-content check. Including
        # them in the review hash would make review -> build invalidate itself.
        if name.startswith('panel/src/resources/manual/'):continue
        if re.fullmatch(r'panel/src/Public/assets/(admin|player|player_v2)/xcvm/usage-guide\.(js|css)',name):continue
        if not name.startswith(ROOTS) or path.suffix.lower() not in EXTENSIONS:continue
        if any(part in EXCLUDED_PARTS for part in path.parts) or path.name.startswith('test_') or path.name.endswith('_test.go'):continue
        if '/config/' in name and not name.startswith('panel/src/Core/Config/'):continue
        if (root/name).is_file() or (indexed.resolve()!=root.resolve() and (indexed/name).is_file()):result.append(name)
    # The SQL seed is user-visible through defaults even though it lives under bin.
    name='panel/src/bin/install/database.sql'
    if (root/name).is_file():result.append(name)
    return sorted(set(result))

def source_hashes(root:pathlib.Path)->dict[str,str]:
    indexed=git_root(root)
    return {name:hashlib.sha256(((root/name) if (root/name).is_file() else (indexed/name)).read_bytes().replace(b'\r\n',b'\n')).hexdigest() for name in source_files(root)}

def discover_routes(root:pathlib.Path)->dict[str,list[dict]]:
    pages={};actions=[]
    for scope in SCOPES:
        name=f'panel/src/Public/routes/{scope}.php';path=root/name
        if not path.exists():continue
        source=path.read_text(encoding='utf-8-sig')
        uses={}
        for m in re.finditer(r'^use\s+([\\\w]+)(?:\s+as\s+(\w+))?\s*;',source,re.M):uses[m.group(2) or m.group(1).split('\\')[-1]]=m.group(1)
        for m in ROUTE.finditer(source):
            verb,route,controller,method=m.groups();full=controller.lstrip('\\') if controller.startswith('\\') else uses.get(controller,controller)
            controller_file='panel/src/'+full.removeprefix('XcVm\\').replace('\\','/')+'.php'
            entry={'id':f'{scope}:{route}','scope':scope,'route':route,'method':verb,'controller':controller_file,'handler':method,'route_source':name,'route_line':source[:m.start()].count('\n')+1}
            if verb=='api':actions.append(entry);continue
            key=entry['id']
            if key in pages:pages[key]['methods']=sorted(set(pages[key]['methods']+[verb]));continue
            entry['methods']=[verb];pages[key]=entry
    return {'pages':list(pages.values()),'actions':actions}

def template_views(root:pathlib.Path,controller:str)->list[str]:
    path=root/controller
    if not path.exists():return []
    source=path.read_text(encoding='utf-8-sig',errors='replace');scope='admin'
    if '/Reseller/' in controller:scope='reseller'
    elif '/PlayerV2/' in controller:scope='player_v2'
    elif '/Player/' in controller:scope='player'
    result=[]
    for name in re.findall(r"(?:->render|render)\(\s*['\"]([a-zA-Z0-9_/-]+)['\"]",source):
        relative=f'panel/src/Public/Views/{scope}/{name}.php'
        if (root/relative).is_file():result.append(relative)
    return sorted(set(result))

def form_names(root:pathlib.Path,views:list[str])->list[dict]:
    """Literal reference index, not a fabricated interpretation of dynamic fields."""
    result={}
    for name in views:
        source=(root/name).read_text(encoding='utf-8-sig',errors='replace')
        for m in re.finditer(r'<(?:input|select|textarea)\b[^>]*\bname\s*=\s*[\x27\x22]([^\x27\x22<>]+)[\x27\x22]',source,re.I):
            field=m.group(1)
            if '<?' in field or field.startswith(('csrf','_token')):continue
            if re.search(r'\btype\s*=\s*[\x27\x22]hidden[\x27\x22]',m.group(0),re.I):continue
            result.setdefault(field,{'name':field,'source':name,'line':source[:m.start()].count('\n')+1})
    return list(result.values())

def fingerprint(values:dict)->str:
    return hashlib.sha256(json.dumps(values,ensure_ascii=False,sort_keys=True,separators=(',',':')).encode()).hexdigest()
