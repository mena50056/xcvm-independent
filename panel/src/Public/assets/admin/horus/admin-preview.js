(function () {
    'use strict';
    var element=document.getElementById('preview-config');
    if (!element) return;
    var config=JSON.parse(element.textContent),ar=config.ar;
    var status=document.getElementById('preview-status'),title=document.getElementById('preview-title'),detail=document.getElementById('preview-detail');
    var retry=document.getElementById('preview-retry'),spinner=document.getElementById('preview-spinner'),clock=document.getElementById('preview-time');
    var began=performance.now(),attempt=0,timer=null,request=null,disposed=false,playing=false,firstPicture=false,assigned=false,serial=0;
    function t(a,e){return ar?a:e;}
    var messages={
        preparing:[t('جارٍ تجهيز مصدر القناة','Preparing the channel source'),t('ننتظر وصول الصورة والصوت من السيرفر.','Waiting for video and audio from the server.')],
        unassigned:[t('القناة غير موزعة على سيرفر','No server is assigned'),t('اختر سيرفرًا للقناة من إعدادات البث.','Assign the channel to a server in stream settings.')],
        stopped:[t('البث متوقف','Stream is stopped'),t('شغّل القناة من إدارة البث ثم أعد المحاولة.','Start the channel in stream management, then retry.')],
        source_failed:[t('تعذّر تشغيل المصدر','The source could not start'),t('راجع المصدر أو المصدر الاحتياطي من إعدادات القناة.','Check the channel source or its backup in stream settings.')],
        server_offline:[t('سيرفر البث غير متصل','Stream server is offline'),t('تأكد من اتصال السيرفر ثم أعد المحاولة.','Check the server connection, then retry.')],
        proxy_unavailable:[t('البروكسي غير متاح','Proxy is unavailable'),t('المعاينة تنتظر البروكسي لحماية رابط السيرفر.','Preview requires the configured proxy to protect the origin.')],
        server_or_proxy_unavailable:[t('مسار الأرشيف غير متاح','Archive route is unavailable'),t('تحقق من سيرفر الأرشيف والبروكسي.','Check the archive server and proxy.')],
        archive_unavailable:[t('الأرشيف غير مفعّل لهذه القناة','Archive is unavailable for this channel'),t('اختر تسجيلًا متاحًا أو راجع إعدادات الأرشيف.','Choose an available recording or check archive settings.')],
        agent_update_required:[t('وكيل اللود يحتاج إلى تحديث','Load balancer agent update required'),t('حدّث وكيل السيرفر لتفعيل المعاينة عبر البروكسي.','Update the server agent to enable preview through the proxy.')],
        not_found:[t('القناة غير موجودة','Stream not found'),''],
        invalid_request:[t('طلب المعاينة غير صالح','Invalid preview request'),''],
        timeout:[t('لم تصل الصورة بعد','Video has not arrived yet'),t('استغرق المصدر وقتًا أطول من المتوقع. أعد المحاولة أو افحص المصدر.','The source took longer than expected. Retry or check the source.')],
        connection:[t('تعذّر الاتصال بالبانل','Cannot reach the panel'),t('تحقق من الاتصال والجلسة ثم أعد المحاولة.','Check your connection and session, then retry.')],
        media:[t('تعذّر تحميل المعاينة','Preview could not load'),t('قد يكون المصدر توقف أو أن البروكسي تعذّر الوصول إليه.','The source may have stopped or the proxy may be unreachable.')],
        unsupported:[t('تعذرت قراءة البث في المتصفح','The browser could not open this stream'),t('قد تكون الصيغة غير مدعومة أو الرابط غير متاح. راجع المصدر والبروكسي أو جرّب مشغّلًا خارجيًا.','The format may be unsupported or the media URL unavailable. Check the source and proxy, or try an external player.')]
    };
    function show(state,busy,compact){
        var text=messages[state]||messages.media;
        status.hidden=false;status.classList.toggle('buffering',!!compact);title.textContent=text[0];detail.textContent=text[1];spinner.hidden=!busy;retry.hidden=!!busy;
        document.body.dataset.previewState=state;
    }
    function clearTimer(){if(timer!==null){clearTimeout(timer);timer=null;}}
    function later(fn,delay){clearTimer();timer=setTimeout(fn,delay);}
    if (typeof window.videojs!=='function'){show('unsupported',false);return;}
    var player=window.videojs('horus-preview-video',{autoplay:'muted',muted:true,fill:true,liveui:true,controls:true,preload:'none',playsinline:true,errorDisplay:false});
    function poll(){
        if (disposed || playing) return;
        if (performance.now()-began>45000){show('timeout',false);return;}
        if(request)request.abort();var controller=new AbortController();request=controller;var current=serial,expired=false;
        var deadline=setTimeout(function(){expired=true;controller.abort();},8000);
        fetch(config.endpoint,{credentials:'same-origin',cache:'no-store',signal:controller.signal,headers:{'X-Requested-With':'XMLHttpRequest'}})
            .then(function(response){if(!response.ok||!response.headers.get('content-type')?.includes('application/json'))throw new Error('session');return response.json();})
            .then(function(data){if(current!==serial||disposed)return;apply(data);})
            .catch(function(error){if((error.name!=='AbortError'||expired)&&current===serial&&!disposed)show('connection',false);})
            .finally(function(){clearTimeout(deadline);});
    }
    function apply(data){
        if (data.name) document.getElementById('preview-name').textContent=data.name;
        if (data.state==='preparing'){show('preparing',true);later(poll,1000);return;}
        if (data.state!=='ready'||!data.url){show(data.state||'media',false);return;}
        document.getElementById('preview-route').textContent=data.proxied?t('المعاينة عبر البروكسي','Preview through proxy'):t('معاينة السيرفر','Server preview');
        if (assigned) return;
        assigned=true;show('preparing',true);
        if(data.on_demand)detail.textContent=t('بدء مصدر المشاهدة عند الطلب…','Starting the on-demand source…');
        if(data.mime==='application/x-mpegURL'){prepareHls(data);return;}
        play(data);
    }
    function prepareHls(data){
        if(disposed)return;
        if(performance.now()-began>45000){assigned=false;show('timeout',false);return;}
        var current=serial,controller=new AbortController();request=controller;
        var deadline=setTimeout(function(){controller.abort();},8000);
        // A previously idle channel may need its first complete HLS segment.
        // Fetching the scoped playlist warms that buffer without restarting it.
        fetch(data.url,{mode:'cors',credentials:'omit',cache:'no-store',signal:controller.signal})
            .then(function(response){
                if(current!==serial||disposed)return null;
                if(response.status===404||response.status>=500){later(function(){prepareHls(data);},1000);return null;}
                if(!response.ok)throw new Error('media');
                return response.text();
            })
            .then(function(body){
                if(current!==serial||disposed||body===null||body===undefined)return;
                if(!body.trimStart().startsWith('#EXTM3U'))throw new Error('format');
                play(data);
            })
            .catch(function(){if(current===serial&&!disposed){assigned=false;show('media',false);}})
            .finally(function(){clearTimeout(deadline);});
    }
    function play(data){
        player.src({src:data.url,type:data.mime});
        var promise=player.play();
        if(promise&&promise.catch)promise.catch(function(error){
            if(error.name==='NotAllowedError'){status.hidden=true;player.bigPlayButton.show();}
        });
        later(function(){if(!playing)show('timeout',false);},Math.max(1000,45000-(performance.now()-began)));
    }
    player.on('loadeddata',function(){
        if(firstPicture)return;firstPicture=true;clock.hidden=false;
        clock.textContent=t('أول صورة: ','First picture: ')+((performance.now()-began)/1000).toFixed(1)+t(' ث',' s');
    });
    player.on('playing',function(){playing=true;clearTimer();status.hidden=true;document.body.dataset.previewState='playing';});
    player.on('waiting',function(){
        if(!playing)return;
        later(function(){show('preparing',true,true);title.textContent=t('جارٍ ملء المخزن المؤقت','Buffering');detail.textContent='';},2000);
    });
    player.on('error',function(){
        playing=false;assigned=false;clearTimer();var error=player.error();
        if(error&&error.code===4){show('unsupported',false);return;}
        if(attempt<2&&performance.now()-began<40000){attempt++;show('preparing',true);later(poll,attempt*1500);}
        else show('media',false);
    });
    retry.addEventListener('click',function(){
        serial++;if(request)request.abort();clearTimer();began=performance.now();attempt=0;playing=false;firstPicture=false;assigned=false;clock.hidden=true;player.pause();player.reset();show('preparing',true);poll();
    });
    window.addEventListener('pagehide',function(){disposed=true;serial++;clearTimer();if(request)request.abort();player.dispose();},{once:true});
    apply(config.initial);
})();
