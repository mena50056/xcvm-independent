"""Build and guard the Arabic operator manual. No application/network access.

Commands: inventory, build, review --note '...', check.
Stage new application source files in Git before review so the source index can
include them. A review is an explicit acknowledgement after reading the diff;
it never invents procedural text or marks an operation tested on production.
"""
from __future__ import annotations
import argparse,base64,collections,datetime,hashlib,html,json,pathlib,re,subprocess,sys
from zoneinfo import ZoneInfo,ZoneInfoNotFoundError
from catalog import discover_routes,fingerprint,form_names,source_hashes,template_views
from settings_reader import settings_fields

HERE=pathlib.Path(__file__).resolve().parent;ROOT=HERE.parents[1]
SCOPE_NAMES={'admin':'الأدمن','reseller':'الموزع','client':'مركز العميل','manager':'مدير اللوحات','player':'المشغل الكلاسيكي','player_v2':'مشغل الويب الحديث'}
REQUIRED=('id','scope','route','title_ar','category','summary','prerequisites','steps','fields','actions','verification','troubleshooting','related','sources')
READER_FIELDS=tuple(key for key in REQUIRED if key!='sources')+('kind',)

def read(path):return json.loads(path.read_text(encoding='utf-8-sig'))
def write(path,data):path.write_text(json.dumps(data,ensure_ascii=False,indent=2)+'\n',encoding='utf-8',newline='\n')
def escape(value):return html.escape(str(value),quote=True)
def page_anchor(identity):return 'p-'+re.sub(r'[^A-Za-z0-9_-]','-',identity)
def clean_ar(text):
    if not isinstance(text,str):return text
    for _ in range(2):
        if text.count('ط')+text.count('ظ')<2:break
        changed=False
        for encoding in ('cp1256','latin1','cp1252'):
            try:candidate=text.encode(encoding).decode('utf-8')
            except UnicodeError:continue
            if candidate!=text and candidate.count('ط')+candidate.count('ظ')<text.count('ط')+text.count('ظ') and re.search('[\u0621-\u064a]',candidate):text=candidate;changed=True;break
        if not changed:break
    return text
def plain(value):
    if isinstance(value,dict):return value.get('description',value.get('label',value.get('text',json.dumps(value,ensure_ascii=False))))
    return str(value)

def content_strings(value):
    if isinstance(value,str):yield value
    elif isinstance(value,dict):
        for item in value.values():yield from content_strings(item)
    elif isinstance(value,list):
        for item in value:yield from content_strings(item)
def bullet(items,ordered=False):
    tag='ol' if ordered else 'ul'
    return '<'+tag+'>'+''.join('<li>'+escape(clean_ar(plain(row)))+'</li>' for row in items)+'</'+tag+'>'

def load_pages(root=ROOT):
    result=[]
    for path in sorted((root/'docs/manual/pages').glob('*.json')):
        doc=read(path);entries=doc.get('pages',doc) if isinstance(doc,dict) else doc
        assert isinstance(entries,list),f'{path.name}: pages must be a list'
        for entry in entries:
            row=dict(entry);row['_document']=path.relative_to(root).as_posix();result.append(row)
    return result

def runtime_artifacts(root):
    """Protected server data and shared public reader code; no full public catalog."""
    output={}
    for path in sorted((root/'docs/manual/pages').glob('*.json')):
        rows=read(path)['pages']
        projected=[{key:row[key] for key in READER_FIELDS if key in row} for row in rows]
        output['panel/src/resources/manual/pages/'+path.name]=json.dumps({'pages':projected},ensure_ascii=False,indent=2)+'\n'
    if (root/'docs/manual/settings_reader.py').exists():
        output['panel/src/resources/manual/settings.json']=json.dumps(settings_fields(root),ensure_ascii=False,indent=2)+'\n'
    for suffix in ('js','css'):
        source=root/('hosted-ui/public/assets/usage-guide.'+suffix)
        if source.exists():
            for scope in ('admin','player','player_v2'):
                output[f'panel/src/Public/assets/{scope}/xcvm/usage-guide.{suffix}']=source.read_text(encoding='utf-8')
    for name in ('cairo-panel-400.woff2','cairo-panel-700.woff2','Cairo-OFL.txt'):
        source=root/'hosted-ui/public/assets'/name
        if source.exists():
            for scope in ('player','player_v2'):
                output[f'panel/src/Public/assets/{scope}/xcvm/{name}']=source.read_bytes()
    return output

def build_runtime(root):
    for relative,body in runtime_artifacts(root).items():
        path=root/relative;path.parent.mkdir(parents=True,exist_ok=True)
        if isinstance(body,bytes):path.write_bytes(body)
        else:path.write_text(body,encoding='utf-8',newline='\n')

def check_runtime(root):
    expected=runtime_artifacts(root)
    actual={path.relative_to(root).as_posix() for path in (root/'panel/src/resources/manual').rglob('*.json')}
    wanted={name for name in expected if name.endswith('.json')}
    assert actual==wanted,'Runtime manual catalog files are stale: run build'
    for relative,body in expected.items():
        path=root/relative
        assert path.is_file() and (path.read_bytes() if isinstance(body,bytes) else path.read_text(encoding='utf-8'))==body,'Runtime manual artifact is stale: '+relative+'; run build'

def check_pages(root=ROOT):
    entries=load_pages(root);seen=set();routes=discover_routes(root);expected={r['id'] for r in routes['pages']}
    for row in entries:
        missing=[key for key in REQUIRED if key not in row];assert not missing,f'{row.get("id")}: missing {missing}'
        assert row['id'] not in seen,'Duplicate page '+row['id'];seen.add(row['id'])
        assert row['scope'] in SCOPE_NAMES,'Unknown scope '+row['scope']
        for key in ('title_ar','category','summary','prerequisites','steps','fields','actions','verification','troubleshooting'):
            assert all(clean_ar(value)==value for value in content_strings(row.get(key))),f'{row["id"]}: invalid Arabic text encoding in {key}; repair UTF-8 source before building'
        assert row['summary'] and len(row['summary'])>=35,'A substantive page summary is required: '+row['id']
        for key in ('steps','verification','troubleshooting','sources'):assert row[key],f'{row["id"]}: empty {key}'
        for key in ('steps','prerequisites','fields','actions','verification','troubleshooting','related','sources'):assert isinstance(row[key],list),f'{row["id"]}: {key} is not a list'
        assert all(isinstance(field,dict) and field.get('name') and field.get('description') for field in row['fields']),'Malformed field reference '+row['id']
        for evidence in row['sources']:
            assert isinstance(evidence,dict) and 'file' in evidence,'Source must include file and line: '+row['id']
            source=root/evidence['file'];assert source.is_file(),'Missing source '+evidence['file']
            count=len(source.read_text(encoding='utf-8-sig',errors='replace').splitlines());assert 1<=int(evidence.get('line',1))<=max(1,count),'Invalid source line '+str(evidence)
    assert expected<=seen,'Undocumented routes: '+','.join(sorted(expected-seen))
    invalid=[r['id'] for r in entries if r['scope'] in ('admin','reseller','player','player_v2') and r['id'] not in expected]
    assert not invalid,'Documented page is not a current route: '+','.join(invalid)
    for row in entries:
        for related in row['related']:assert related in seen or related.startswith('settings:'),row['id']+' links unknown page '+related
    return entries,routes

def code_revision(root=ROOT):
    repo=root if (root/'.git').exists() else root/'github-ready'
    return subprocess.check_output(['git','-C',str(repo),'rev-parse','HEAD'],text=True).strip()

def review(root,note,date):
    assert len(note.strip())>=30,'Describe the reviewed user-facing change, or why workflows are unchanged (30+ characters)'
    entries,routes=check_pages(root)
    if date:now=datetime.date.fromisoformat(date).isoformat()
    else:
        try:now=datetime.datetime.now(ZoneInfo('Africa/Cairo')).date().isoformat()
        except ZoneInfoNotFoundError:raise ValueError('Cairo timezone data is unavailable; pass --date with the client date (YYYY-MM-DD)')
    basis={'schema':1,'reviewed_on':now,'review_note':note.strip(),'basis_revision':code_revision(root),'sources':source_hashes(root),'pages':{r['id']:fingerprint({k:v for k,v in r.items() if not k.startswith('_')}) for r in entries},'settings_reference_sha256':hashlib.sha256((root/'docs/settings-guide-ar.html').read_bytes()).hexdigest(),'journeys_sha256':hashlib.sha256((root/'docs/manual/journeys.json').read_bytes()).hexdigest() if (root/'docs/manual/journeys.json').exists() else None}
    basis['review_id']=fingerprint(basis)
    path=root/'docs/manual/source-review.json'
    history_path=root/'docs/manual/reviews.json';history=read(history_path) if history_path.exists() else {'reviews':[]}
    prior=read(path) if path.exists() else None
    if prior and prior.get('review_id')==basis['review_id']:return basis
    history['reviews'].append({key:basis[key] for key in ['reviewed_on','review_note','basis_revision','review_id']})
    history['reviews']=history['reviews'][-100:];write(path,basis);write(history_path,history)
    return basis

def check_freshness(root=ROOT):
    path=root/'docs/manual/source-review.json';assert path.exists(),'Manual has not been reviewed: run review after updating its pages'
    record=read(path);current=source_hashes(root)
    changed=[name for name in sorted(set(current)|set(record['sources'])) if current.get(name)!=record['sources'].get(name)]
    assert not changed,'Manual review is stale for application files:\n'+'\n'.join(changed[:30])+'\nUpdate the affected Arabic pages, then run review with a meaningful note.'
    entries,_=check_pages(root);actual={r['id']:fingerprint({k:v for k,v in r.items() if not k.startswith('_')}) for r in entries}
    assert actual==record['pages'],'Manual content changed: review and rebuild the generated guide'
    assert hashlib.sha256((root/'docs/settings-guide-ar.html').read_bytes()).hexdigest()==record['settings_reference_sha256'],'The settings volume changed: review and rebuild the full manual'
    journeys=root/'docs/manual/journeys.json'
    assert (hashlib.sha256(journeys.read_bytes()).hexdigest() if journeys.exists() else None)==record.get('journeys_sha256'),'The operating journeys changed: review and rebuild the full manual'
    expected=render(root,entries,record)
    assert (root/'docs/manual/index-ar.html').read_text(encoding='utf-8')==expected,'Generated manual is stale: run build'
    check_runtime(root)
    return {'accepted':True,'documented_pages':len(entries),'route_coverage':len(discover_routes(root)['pages']),'watched_source_files':len(current),'reviewed_on':record['reviewed_on'],'review_id':record['review_id']}

def source_link(entry,revision):
    relative=entry['file'];line=int(entry.get('line',1));label=pathlib.PurePosixPath(relative).name+':'+str(line)
    return '<a target="_blank" rel="noopener" href="https://github.com/mena50056/xcvm-independent/blob/'+escape(revision)+'/'+escape(relative)+'#L'+str(line)+'">'+escape(label)+'</a>'

def render(root,entries,record):
    scopes=collections.Counter(r['scope'] for r in entries);routes={r['id']:r for r in discover_routes(root)['pages']};sections=collections.defaultdict(list)
    for row in entries:sections[(row['scope'],row['category'])].append(row)
    font=root/'panel/src/Public/assets/admin/xcvm/cairo-panel-400.woff2';bold=root/'panel/src/Public/assets/admin/xcvm/cairo-panel-700.woff2'
    styles=(root/'docs/manual/manual.css').read_text(encoding='utf-8').replace('@@FONT400@@',base64.b64encode(font.read_bytes()).decode()).replace('@@FONT700@@',base64.b64encode(bold.read_bytes()).decode())
    output=['<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>AZIPTV - دليل استخدام البانل الكامل</title><style>'+styles+'</style></head><body><main>']
    output.append('<header class="cover"><div class="eyebrow">AZIPTV · دليل المستخدم والمشغّل</div><h1>المانوال العربي الكامل للبانل</h1><p>كل صفحة وطريقة استخدامها، من إنشاء لوحة عميل وربط المين، إلى إدارة المحتوى والمشتركين والمراقبة والنسخ والتحديث والاستعادة.</p><p>مراجعة: '+escape(record['reviewed_on'])+' · أساس الكود: <code>'+escape(record['basis_revision'][:12])+'</code></p><p class="cover-actions"><a href="#manual-search">البحث وفهرس الصفحات</a> · <a href="#journeys">خطوات البداية للنهاية</a> · <a href="../settings-guide-ar.html">دليل الإعدادات التفصيلي</a></p></header>')
    output.append('<div class="stats"><div><strong>'+str(len(entries))+'</strong>صفحة وحالة واجهة ومسار خدمة موثّق</div><div><strong>'+str(len(routes))+'</strong>مسارًا مسجّلًا مغطّى بالكامل</div><div><strong>382</strong>خيار إعدادات في المجلد التفصيلي</div><div><strong>6</strong>نطاقات استخدام وصلاحيات</div></div>')
    output.append('<section class="intro"><h2>اقرأ هذا أولًا</h2><p>يشرح الدليل السلوك الموجود في الكود الحالي. لا يعني وجود صفحة في الدليل أنها مفعّلة لكل حساب؛ ظهورها تحدده الصلاحيات، ودور السيرفر، والخدمات المثبتة. الشرح مراجعة للكود وليس ادعاء تنفيذ كل إجراء على الإنتاج. أي إجراء يبدأ بثًا أو يوقفه أو يحذف أو يعيد التنصيب موضّح كإجراء له أثر، ولا تنفذه لمجرد تجربة الصفحة.</p><p>الأدمن يدير خدمة IPTV، والموزع يدير موارده والمشتركين المسموحين له. مدير اللوحات يدير اشتراكات اللوحات وربطها، ومركز العميل ينفذ إعداد المين وصيانته. بيانات مشاهدة المشترك ليست بيانات دخول مدير اللوحات أو SSH.</p><p>المين مستقل عن واجهة الإدارة في التصميم المستضاف. توقف الواجهة لا يعني إيقاف المشاهدات القائمة تلقائيًا، لكن الإدارة الجديدة تحتاج عودة الاتصال والخدمات اللازمة. لا تستخدم عنوان سيرفر الواجهة باعتباره عنوان بث المين.</p><p>المسارات الفنية في البطاقات نسبية إلى نطاق البانل أو رابط الدخول المصرح لك. لا يحتوي الدليل كلمات مرور أو مفاتيح أو عناوين سيرفرات فعلية.</p><p><a href="../settings-guide-ar.html">افتح المجلد التفصيلي للإعدادات: وظيفة كل حقل والافتراضي والتوصية</a>.</p></section>')
    runbooks=root/'docs/manual/journeys.json'
    if runbooks.exists():
        output.append('<section id="journeys" class="intro"><h2>رحلات العمل من البداية للنهاية</h2>')
        for journey in read(runbooks)['journeys']:
            output.append('<article class="journey"><h3>'+escape(journey['title_ar'])+'</h3>'+bullet(journey['steps'],True)+'<p class="note">'+escape(journey['verification'])+'</p></article>')
        output.append('</section>')
    output.append('<nav class="scope-index">'+''.join('<a href="#scope-'+scope+'">'+SCOPE_NAMES[scope]+' ('+str(count)+')</a>' for scope,count in scopes.items())+'</nav>')
    output.append('<div class="toolbar"><input id="manual-search" type="search" placeholder="اسم الصفحة أو مسارها أو الإجراء الذي تحتاجه" aria-label="بحث في الدليل"><select id="manual-scope" aria-label="نوع المستخدم"><option value="">كل الصلاحيات</option>'+''.join('<option value="'+s+'">'+v+'</option>' for s,v in SCOPE_NAMES.items())+'</select><button id="manual-print" type="button">طباعة</button><span id="manual-count" aria-live="polite">'+str(len(entries))+' بندًا</span></div>')
    current_scope=None
    # A document may append a utility for a scope after another scope's pages.
    # Keep each scope contiguous so its heading/anchor appears exactly once.
    for (scope,category),rows in sorted(sections.items(),key=lambda item:list(scopes).index(item[0][0])):
        if scope!=current_scope:
            if current_scope is not None:output.append('</section>')
            output.append('<section class="scope-section" id="scope-'+scope+'"><h2>'+SCOPE_NAMES[scope]+'</h2>');current_scope=scope
        output.append('<div class="category-group"><h3 class="category-title">'+escape(category)+'</h3>')
        for row in rows:
            kind=row.get('kind','page');kindtext={'page':'صفحة استخدام','utility':'مسار خدمة مساعد','action':'إجراء داخلي','alias':'عنوان بديل','redirect':'إعادة توجيه'}.get(kind,kind)
            output.append('<article class="manual-page searchable" id="'+page_anchor(row['id'])+'" data-scope="'+scope+'"><div class="page-title"><h3>'+escape(clean_ar(row['title_ar']))+'</h3><span class="badge">'+escape(kindtext)+'</span></div><p class="technical"><code>'+escape(row['id'])+'</code><span>المسار: <code>'+escape(row['route'])+'</code></span></p><p class="summary">'+escape(clean_ar(row['summary']))+'</p>')
            if row['prerequisites']:output.append('<h4>قبل أن تبدأ</h4>'+bullet(row['prerequisites']))
            output.append('<h4>طريقة الاستخدام خطوة بخطوة</h4>'+bullet(row['steps'],True))
            if row['fields']:output.append('<h4>الحقول والاختيارات المهمة</h4><table class="fields"><thead><tr><th>الحقل أو الاختيار</th><th>وظيفته وكيف تختاره</th></tr></thead><tbody>'+''.join('<tr><td><bdi>'+escape(clean_ar(plain(f['name'])))+'</bdi></td><td>'+escape(clean_ar(plain(f['description'])))+'</td></tr>' for f in row['fields'])+'</tbody></table>')
            if row['actions']:output.append('<h4>الأزرار والإجراءات وأثرها</h4>'+bullet(row['actions']))
            output.append('<div class="check-block"><h4>كيف تعرف أن الخطوة نجحت؟</h4>'+bullet(row['verification'])+'</div><div class="trouble"><h4>لو واجهت مشكلة</h4>'+bullet(row['troubleshooting'])+'</div>')
            if row['related']:output.append('<p class="related"><b>الخطوة المرتبطة:</b> '+ ' · '.join('<a href="'+('../settings-guide-ar.html#'+item.split(':',1)[1] if item.startswith('settings:') else '#'+page_anchor(item))+'">'+escape(next((r['title_ar'] for r in entries if r['id']==item),item))+'</a>' for item in row['related'])+'</p>')
            if row['id'] in routes:
                route=routes[row['id']];views=template_views(root,route['controller']);names=form_names(root,views)
                if names:output.append('<details class="field-index"><summary>فهرس تقني لحقول القالب ('+str(len(names))+')</summary><p>هذه أسماء الحقول الثابتة المقروءة من القالب؛ الشرح التشغيلي أعلاه هو المرجع. قد توجد حقول ديناميكية أو مخفية حسب النوع والصلاحية.</p><p>'+ ' · '.join('<code>'+escape(f['name'])+'</code>' for f in names)+'</p></details>')
            output.append('<details class="sources"><summary>مرجع التنفيذ في الكود</summary><p>'+ ' · '.join(source_link(e,'main') for e in row['sources'])+'</p></details></article>')
        output.append('</div>')
    if current_scope:output.append('</section>')
    output.append('<section class="intro" id="technical-appendix"><h2>ملحق الإجراءات التقنية</h2><p>الواجهات الآلية التالية ليست صفحات مستقلة لزيارتها أو روابط مشاهدة. تستخدمها الأزرار والجداول حسب الحساب وCSRF والتحقق في الخادم. لا تستبدل استعمال الواجهة بفتح أسماء API يدويًا، ولا تعتبر وجود إجراء في المصدر صلاحية لتشغيله.</p><details><summary>فهرس إجراءات API المسجلة ('+str(len(discover_routes(root)['actions']))+')</summary><table><thead><tr><th>النطاق</th><th>اسم الإجراء</th><th>المعالج</th></tr></thead><tbody>'+''.join('<tr><td>'+SCOPE_NAMES[a['scope']]+'</td><td><code>'+escape(a['route'])+'</code></td><td><code>'+escape(pathlib.PurePosixPath(a['controller']).name+'::'+a['handler'])+'</code></td></tr>' for a in discover_routes(root)['actions'])+'</tbody></table></details></section>')
    output.append('<section class="intro"><h2>كيف يبقى الدليل محدثًا؟</h2><p>يراجع فحص المشروع المسارات ومحتوى التطبيق مقابل بصمة آخر مراجعة. إضافة صفحة غير موثقة، أو تغيير ملف تطبيق دون مراجعة الدليل، أو نسيان إعادة بناء HTML يفشل الفحص. هذا الفحص يكشف التقادم؛ تفسير السلوك الجديد وكتابة خطواته يحتاجان مراجعة فعلية للكود.</p><p>كل تعديل مؤثر يتبعه تحديث الصفحات المرتبطة ومرجع الإعدادات عند الحاجة، ثم تسجيل ملخص مراجعة وإعادة البناء والفحص. لا تُحدّث البصمات فقط لإسكات الفحص، ولا تصف ميزة بأنها اختبرت على الحقيقي إذا كانت مراجعتها قراءة كود فقط. الصفحات التي تضيفها وحدات خارج المستودع تحتاج إدراجًا جديدًا عند تركيبها.</p><p>آخر مراجعة: '+escape(record['reviewed_on'])+' · '+escape(record['review_note'])+'</p></section>')
    script=(root/'docs/manual/manual.js').read_text(encoding='utf-8')
    license_text=(root/'hosted-ui/public/assets/Cairo-OFL.txt').read_text(encoding='utf-8')
    output.append('<footer>AZIPTV · دليل التشغيل العربي · لا يحتوي بيانات دخول فعلية</footer></main><template id="embedded-cairo-license"><pre>'+escape(license_text)+'</pre></template><script>'+script+'</script></body></html>')
    return '\n'.join(output)+'\n'

def main():
    parser=argparse.ArgumentParser(description=__doc__);parser.add_argument('command',choices=['inventory','build','review','check']);parser.add_argument('--note',default='');parser.add_argument('--date');args=parser.parse_args()
    if args.command=='inventory':print(json.dumps(discover_routes(ROOT),ensure_ascii=False,indent=2));return
    if args.command=='review':record=review(ROOT,args.note,args.date);print(json.dumps({'reviewed':True,'review_id':record['review_id'],'source_files':len(record['sources'])}));return
    if args.command=='build':
        entries,_=check_pages(ROOT);record=read(HERE/'source-review.json');(HERE/'index-ar.html').write_text(render(ROOT,entries,record),encoding='utf-8',newline='\n');build_runtime(ROOT);print(json.dumps({'built':True,'pages':len(entries),'runtime_artifacts':len(runtime_artifacts(ROOT))}));return
    print(json.dumps(check_freshness(ROOT),ensure_ascii=False))

if __name__=='__main__':
    try:main()
    except (AssertionError,ValueError) as error:print('MANUAL_CHECK_FAILED: '+str(error),file=sys.stderr);raise SystemExit(1)
