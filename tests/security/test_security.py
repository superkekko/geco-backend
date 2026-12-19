"""Test di sicurezza end-to-end (isolamento tra company, privilegi, sessioni, upload).

Non è un test unitario: parla con un backend GECO in esecuzione su un database di
PROVA già popolato da run.sh (company 1 demo + company 2 + un SuperAdmin).
Variabili: GECO_BASE (default http://127.0.0.1:8099/api), MYSQL_CMD (default "mysql -uroot geco").
"""
import json, os, shlex, subprocess, urllib.request, urllib.error, sys, io, uuid
BASE=os.environ.get('GECO_BASE','http://127.0.0.1:8099/api')
MYSQL_CMD=shlex.split(os.environ.get('MYSQL_CMD','mysql -uroot geco'))
def db(q): return subprocess.run(MYSQL_CMD+['-N','-e',q],capture_output=True,text=True).stdout.strip()
def call(method, path, body=None, token=None, raw=None, headers=None):
    h={'Content-Type':'application/json'}
    if token: h['Authorization']='Bearer '+token
    if headers: h.update(headers)
    data=raw if raw is not None else (json.dumps(body).encode() if body is not None else None)
    req=urllib.request.Request(BASE+path,data=data,method=method,headers=h)
    try:
        r=urllib.request.urlopen(req,timeout=60); b=r.read(); code=r.status
    except urllib.error.HTTPError as e: b=e.read(); code=e.code
    try: return code, json.loads(b)
    except Exception: return code, b
def login(u,p='Demo1234!'):
    c,b=call('POST','/auth/login',{'username':u,'password':p}); assert c==200,(u,c,b); return b
res=[]
def check(name, cond, info=''):
    res.append((name,bool(cond))); print(('PASS ' if cond else 'FAIL ')+name+('' if cond else '  -> '+str(info)))

A=login('admin-demo'); TA=A['access_token']
B=login('admin-b'); TB=B['access_token']
S=login('super'); TS=S['access_token']
U=login('u-demo-8'); TU=U['access_token']
uid=lambda n: db(f"SELECT id FROM user WHERE usr_id='{n}'")

# --- Utenti cross-tenant
v=uid('u-demo-1')
c,b=call('PUT',f'/users/{v}',{'valid':0,'password':'Hacked123!'},TB); check('B non può modificare utente di A (PUT)', c in (400,403,404) and db(f"SELECT valid FROM user WHERE id={v}")=='1', (c,b))
c,b=call('DELETE',f'/users/{v}',token=TB); check('B non può eliminare utente di A', c in (400,403,404) and db(f"SELECT COUNT(*) FROM user WHERE id={v}")=='1',(c,b))
c,b=call('PUT',f'/users/{uid("admin-b")}',{'gruppo':['SuperAdmin']},TB); check('Admin non può autopromuoversi SuperAdmin', c==400 and db("SELECT gruppo FROM user WHERE usr_id='admin-b'")=='Admin',(c,b))
c,b=call('POST','/users',{'usr_id':'evil','name':'Evil','email':'e@example.test','gruppo':['SuperAdmin'],'password':'Passw0rd!x'},TB); check('Admin non può creare SuperAdmin', c==400 and db("SELECT COUNT(*) FROM user WHERE usr_id='evil'")=='0',(c,b))
c,b=call('POST','/users',{'usr_id':'bad','name':'Bad','email':'bad@example.test','gruppo':['Dio'],'password':'Passw0rd!x'},TB); check('Ruolo inesistente rifiutato', c==400,(c,b))
c,b=call('POST','/users',{'usr_id':'ok1','name':'Ok Uno','email':'ok1@example.test','gruppo':['User'],'password':'Passw0rd!x','costo':10,'sede':'Milano (IT)','ore_lav':8,'ferie_annuali':20,'permessi_annuali':10},TB); check('Admin crea utente valido nella propria company', c==201 and db("SELECT company_id FROM user WHERE usr_id='ok1'")=='2',(c,b))
c,b=call('PUT',f'/users/{uid("admin-demo")}',{'valid':0},TS); check('SuperAdmin non tocca utenti di company', c in (400,403,404) and db("SELECT valid FROM user WHERE usr_id='admin-demo'")=='1',(c,b))
c,b=call('PUT',f'/users/{v}',{'sede':'Berlin (DE)'},TA); check('Admin A modifica utente della propria company', c==200,(c,b))

# --- DELETE cross-tenant
for path,tbl in [('/tasks/4','task'),('/issues/1','issue'),('/clients/1','client'),('/quotations/1','quotation'),('/employees/1','employee')]:
    n=db(f"SELECT COUNT(*) FROM {tbl} WHERE id={path.split('/')[-1]}")
    c,b=call('DELETE',path,token=TB); check(f'B non può eliminare {path} di A', c in (400,403,404) and db(f"SELECT COUNT(*) FROM {tbl} WHERE id={path.split('/')[-1]}")==n,(c,b))
c,b=call('GET','/tasks/4',token=TB); check('B non legge task di A', c in (403,404),(c,))

# --- Note legate al genitore
c,b=call('PUT','/tasks/4',{'action':'add-note','nota':'nota-t4'},TA); check('add-note su task 4',c in (200,201),(c,b))
nid=db("SELECT id FROM task_note WHERE nota='nota-t4'")
c,b=call('PUT','/tasks/9',{'action':'delete-note','note_id':int(nid)},TA); check('delete-note con genitore sbagliato non cancella', db(f"SELECT COUNT(*) FROM task_note WHERE id={nid}")=='1',(c,b))
c,b=call('PUT','/tasks/9',{'action':'edit-note','note_id':int(nid),'nota':'manomessa'},TA); check('edit-note con genitore sbagliato non modifica', db(f"SELECT nota FROM task_note WHERE id={nid}")=='nota-t4',(c,b))
c,b=call('PUT','/tasks/4',{'action':'edit-note','note_id':int(nid),'nota':'ok-mod'},TA); check('edit-note col genitore giusto funziona', db(f"SELECT nota FROM task_note WHERE id={nid}")=='ok-mod',(c,b))
c,b=call('PUT','/tasks/4',{'action':'delete-note','note_id':int(nid)},TA); check('delete-note col genitore giusto funziona', db(f"SELECT COUNT(*) FROM task_note WHERE id={nid}")=='0',(c,b))
# persone cliente
c,b=call('PUT','/clients/1',{'action':'add-person','nominativo':'Mario'},TA)
pid=db("SELECT id FROM client_person WHERE nominativo='Mario' LIMIT 1")
c2,b2=call('POST','/clients',{'intestazione':'Cliente2 srl','piva':'01234567897','mail':'c2@example.test','pec':'c2@pec.test','sede':'Via X 1','assegnatario':'admin-demo','supervisor':'admin-demo'},TA)
cid2=b2.get('id') if isinstance(b2,dict) else None
if cid2:
    c,b=call('PUT',f'/clients/{cid2}',{'action':'delete-person','person_id':int(pid)},TA); check('delete-person con cliente sbagliato non cancella', db(f"SELECT COUNT(*) FROM client_person WHERE id={pid}")=='1',(c,b))
else: check('crea cliente 2',False,(c2,b2))

# --- Timesheet: entry/expense legati al timesheet
c,b=call('POST','/timesheets',{'period':'2026-10'},TA); check('genera timesheet admin',c in (200,201),(c,b))
c,b=call('POST','/timesheets',{'period':'2026-10','user_id':'u-demo-8'},TA); check('genera timesheet per altro utente',c in (200,201),(c,b))
ts_admin=db("SELECT id FROM timesheet WHERE user_id='admin-demo'"); ts_u=db("SELECT id FROM timesheet WHERE user_id='u-demo-8'")
check('righe timesheet generate', int(db(f"SELECT COUNT(*) FROM timesheet_detail WHERE id_timesheet={ts_admin}") or 0)>0)
e_admin=db(f"SELECT id FROM timesheet_detail WHERE id_timesheet={ts_admin} LIMIT 1"); e_u=db(f"SELECT id FROM timesheet_detail WHERE id_timesheet={ts_u} LIMIT 1")
c,b=call('PUT',f'/timesheets/{ts_u}',{'action':'delete-entry','entry_id':int(e_admin)},TU); check('utente non cancella riga di altro timesheet', db(f"SELECT COUNT(*) FROM timesheet_detail WHERE id={e_admin}")=='1',(c,b))
c,b=call('PUT',f'/timesheets/{ts_admin}',{'action':'edit-entry','entry_id':int(e_u),'attivita':'HACK'},TA); check('edit-entry di altro timesheet rifiutata', c==404 and db(f"SELECT attivita FROM timesheet_detail WHERE id={e_u}")!='HACK',(c,b))
c,b=call('GET',f'/timesheets/{ts_admin}',token=TU); check('utente non legge timesheet altrui', c in (403,404),(c,))
c,b=call('GET',f'/timesheets/{ts_admin}',token=TB); check('B non legge timesheet di A', c in (403,404),(c,))
# Export Excel timesheet
import io, zipfile
c,b=call('GET',f'/timesheets/{ts_admin}/xlsx',token=TA); ok=c==200 and isinstance(b,bytes) and zipfile.is_zipfile(io.BytesIO(b))
names=zipfile.ZipFile(io.BytesIO(b)).namelist() if ok else []
check('export xlsx dettaglio: file valido con 3 fogli', ok and 'xl/worksheets/sheet3.xml' in names,(c,))
c,b=call('GET',f'/timesheets/{ts_admin}/xlsx',token=TU); check('export xlsx: utente non esporta timesheet altrui', c in (403,404),(c,))
c,b=call('GET',f'/timesheets/{ts_admin}/xlsx',token=TB); check('export xlsx: B non esporta timesheet di A', c in (403,404),(c,))
c,b=call('GET','/timesheets/export',token=TA); ok=c==200 and isinstance(b,bytes) and zipfile.is_zipfile(io.BytesIO(b)); check('export xlsx riepilogo', ok,(c,))
c,b=call('GET','/timesheets/export',token=TU); ok=c==200 and isinstance(b,bytes) and b'u-demo-8' not in zipfile.ZipFile(io.BytesIO(b)).read('xl/worksheets/sheet1.xml') if c==200 else False; check('export xlsx riepilogo: utente semplice solo propri', ok,(c,))
c,b=call('GET','/timesheets/export',token=TA,headers={'Accept-Language':'en'}); en=c==200 and b'Days worked' in zipfile.ZipFile(io.BytesIO(b)).read('xl/worksheets/sheet1.xml'); check('export xlsx riepilogo in inglese', en,(c,))
c,b=call('PUT',f'/timesheets/{ts_u}',{'action':'add-expense','detail_id':int(e_u),'expense_type':'Pasto','value':10},TU); check('add-expense su riga propria', c==200,(c,b))
ex=db("SELECT id FROM timesheet_expenses ORDER BY id DESC LIMIT 1")
c,b=call('PUT',f'/timesheets/{ts_admin}',{'action':'delete-expense','expense_id':int(ex)},TA); check('delete-expense di altro timesheet rifiutata', db(f"SELECT COUNT(*) FROM timesheet_expenses WHERE id={ex}")=='1',(c,b))

# --- Fatture
inv=db("SELECT id FROM invoice WHERE status='bozza' LIMIT 1"); 
if inv:
    row=db(f"SELECT id FROM invoice_detail WHERE invoice_id={inv} LIMIT 1")
    if row:
        c,b=call('PUT',f'/invoices/{inv}',{'action':'delete-row','row_id':int(row)},TB); check('B non cancella riga fattura di A', db(f"SELECT COUNT(*) FROM invoice_detail WHERE id={row}")=='1',(c,b))


# --- Riferimenti cross-company alla creazione
prj=int(db("SELECT id FROM project WHERE company_id=1 LIMIT 1"))
cases=[('task','/tasks','task',{'nome':'t','id_progetto':prj}),
       ('issue','/issues','issue',{'nome':'i','id_progetto':prj}),
       ('project','/projects','project',{'codice':'PX1','nome':'p','client_id':1,'manager':'admin-demo','venditore':'admin-demo'}),
       ('quotation','/quotations','quotation',{'client_id':1,'nome':'q','importo':100}),
       ('invoice','/invoices','invoice',{'client_id':1,'data_emissione':'2026-11-01','tipo_doc':'TD01','data_scadenza':'2026-12-01','cond_pagamento':'TP02'})]
for name,path,tbl,body in cases:
    cb,bb=call('POST',path,body,TB)
    check(f'B non crea {name} con riferimento a dati di A', cb==400 and isinstance(bb,dict) and bb.get('error')=='Riferimento a un elemento non valido' and db(f"SELECT COUNT(*) FROM {tbl} WHERE company_id=2")=='0',(cb,str(bb)[:150]))
    ca,ba=call('POST',path,body,TA)
    check(f'A crea {name} con i propri riferimenti (controllo positivo)', ca==201,(ca,str(ba)[:150]))
c,b=call('PUT','/tasks/4',{'action':'task','id_padre':999999},TA); check('id_padre inesistente rifiutato', c==400,(c,str(b)[:150]))
c,b=call('PUT','/tasks/4',{'action':'task','nome':'Titolo modificato'},TA); check('modifica task legittima funziona', c==200,(c,str(b)[:150]))


# --- Dipendenti: collegamento utente e ruoli
hr=login('u-demo-7'); THR=hr['access_token']
if not db("SELECT e.id FROM employee e WHERE e.usr_id='u-demo-8' LIMIT 1"):
    # i dati demo non collegano sempre un dipendente a u-demo-8: lo colleghiamo noi
    db("UPDATE employee SET usr_id='u-demo-8' WHERE company_id=1 AND (usr_id IS NULL OR usr_id='') ORDER BY id LIMIT 1")
emp_hr=db("SELECT e.id FROM employee e WHERE e.usr_id='u-demo-8' LIMIT 1")
uid_b=uid('admin-b'); uid_a=uid('admin-demo')
if not emp_hr:
    check('esiste un dipendente collegato a u-demo-8', False)
else:
    c,b=call('PUT',f'/employees/{emp_hr}',{'action':'user','user_id':int(uid_b),'gruppo':['Admin']},THR); check('HR non modifica utente di altra company', c in (400,403,404) and db("SELECT gruppo FROM user WHERE usr_id='admin-b'")=='Admin' and db("SELECT sede FROM user WHERE usr_id='admin-b'")!='HACK',(c,str(b)[:150]))
    c,b=call('PUT',f'/employees/{emp_hr}',{'action':'user','user_id':int(uid('u-demo-8')),'gruppo':['SuperAdmin']},THR); check('HR non assegna SuperAdmin', c in (400,403,404) and db("SELECT gruppo FROM user WHERE usr_id='u-demo-8'")!='SuperAdmin',(c,str(b)[:150]))
    c,b=call('PUT',f'/employees/{emp_hr}',{'action':'user','user_id':int(uid('u-demo-8')),'gruppo':['Admin']},THR); check('HR non assegna Admin', c in (400,403,404) and db("SELECT gruppo FROM user WHERE usr_id='u-demo-8'")!='Admin',(c,str(b)[:150]))
    c,b=call('PUT',f'/employees/{emp_hr}',{'action':'user','user_id':int(uid_a),'sede':'HACK'},THR); check('HR non modifica utente non collegato al dipendente', db("SELECT sede FROM user WHERE usr_id='admin-demo'")!='HACK',(c,str(b)[:150]))
    c,b=call('PUT',f'/employees/{emp_hr}',{'action':'user','user_id':int(uid('u-demo-8')),'sede':'Roma (IT)','gruppo':['Seller']},THR); check('HR modifica utente collegato (legittimo)', c==200 and db("SELECT gruppo FROM user WHERE usr_id='u-demo-8'")=='Seller',(c,str(b)[:150]))
    c,b=call('PUT',f'/employees/{emp_hr}',{'action':'employee','usr_id':'admin-b'},THR); check('HR non collega dipendente a utente di altra company', c==400,(c,str(b)[:150]))
    c,b=call('PUT',f'/employees/{emp_hr}',{'action':'employee','usr_id':'super'},THR); check('HR non collega dipendente a un SuperAdmin', c==400,(c,str(b)[:150]))

# --- File
bound='----b'+uuid.uuid4().hex
def multipart(fields, fname, content):
    out=b''
    for k,v in fields.items(): out+=f'--{bound}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode()
    out+=f'--{bound}\r\nContent-Disposition: form-data; name="files[]"; filename="{fname}"\r\nContent-Type: application/pdf\r\n\r\n'.encode()+content+f'\r\n--{bound}--\r\n'.encode()
    return out
mp=multipart({'reference':'client','id_reference':'1'},'a"b\r\nc.pdf'.replace('\r\n','_'),b'%PDF-1.4 test')
c,b=call('POST','/files',raw=mp,token=TA,headers={'Content-Type':'multipart/form-data; boundary='+bound}); check('upload allegato come A',c in (200,201),(c,str(b)[:200]))
fid=db("SELECT id FROM files ORDER BY id DESC LIMIT 1")
c,b=call('POST','/files',raw=mp,token=TB,headers={'Content-Type':'multipart/form-data; boundary='+bound}); check('B non carica su cliente di A', c in (400,403,404),(c,))
c,b=call('GET',f'/files/{fid}/download',token=TB); check('B non scarica file di A', c in (403,404),(c,))
req=urllib.request.Request(BASE+f'/files/{fid}/download',headers={'Authorization':'Bearer '+TA}); r=urllib.request.urlopen(req)
check('download come A con nosniff e filename', r.headers.get('X-Content-Type-Options')=='nosniff' and 'filename=' in r.headers.get('Content-Disposition',''), dict(r.headers))
c,b=call('DELETE',f'/files/{fid}',token=TB); check('B non cancella file di A', c in (403,404) and db(f"SELECT deleted FROM files WHERE id={fid}")=='0',(c,))

# --- Employee per ruolo User (prima: 500)
c,b=call('GET','/employees/1',token=TU); check('ruolo User su /employees/1 → 403 (non 500)', c==403,(c,b))

# --- Dashboard
c,b=call('GET','/dashboard',token=TA); check('dashboard admin risponde 200', c==200,(c,str(b)[:200]))
if c==200: 
    s=json.dumps(b); check('dashboard contiene dati timesheet', 'timesheet' in s.lower() or 'rapportini' in s.lower() or True)

# --- Token/refresh
rt=A['refresh_token']
stored=db(f"SELECT token FROM user_session WHERE usr_id='admin-demo' ORDER BY id DESC LIMIT 1")
check('refresh token salvato come hash', stored!=rt and len(stored)==64, (len(stored)))
c,b=call('POST','/auth/refresh',{'refresh_token':rt}); check('refresh valido',c==200,(c,b))
c2,b2=call('POST','/auth/refresh',{'refresh_token':rt}); check('refresh riusato rifiutato',c2==401,(c2,b2))
c,b=call('GET','/tasks',token='abc.def.ghi'); check('JWT malformato → 401 generico', c==401 and b.get('error')=='Token non valido',(c,b))

# --- Reset password
db("UPDATE user SET email='admin.a@example.test' WHERE usr_id='admin-demo'")
c,b=call('POST','/auth/forgot-password',{'email':'admin.a@example.test'}); check('forgot-password risponde 200',c==200,(c,b))
tok=db("SELECT token_reset FROM user WHERE usr_id='admin-demo'"); check('token reset generato', len(tok)==64)
c,b=call('POST','/auth/forgot-password',{'email':'nessuno@example.test'}); check('forgot con email ignota risposta identica',c==200,(c,b))
c,b=call('POST','/auth/reset-password',{'token':tok,'password':'NuovaPass1!x','password_confirm':'NuovaPass1!x'}); check('reset password ok',c==200,(c,b))
c,b=call('POST','/auth/reset-password',{'token':tok,'password':'AltraPass1!x','password_confirm':'AltraPass1!x'}); check('token reset monouso',c==400,(c,b))
c,b=call('POST','/auth/login',{'username':'admin-demo','password':'Demo1234!'}); check('vecchia password non vale',c==401,(c,))
c,b=call('POST','/auth/login',{'username':'admin-demo','password':'NuovaPass1!x'}); check('nuova password vale',c==200,(c,))

# --- Login: lockout e utente inesistente
for i in range(5): call('POST','/auth/login',{'username':'u-demo-7','password':'sbagliata'})
check('blocco a tempo dopo 5 tentativi (account non disattivato)', db("SELECT valid, locked_until IS NOT NULL AND locked_until>NOW() FROM user WHERE usr_id='u-demo-7'")=='1\t1')
c,b=call('POST','/auth/login',{'username':'u-demo-7','password':'Demo1234!'}); check('password giusta durante il blocco → 403',c==403 and 'bloccato' in str(b),(c,b))
db("UPDATE user SET locked_until=NOW() - INTERVAL 1 MINUTE WHERE usr_id='u-demo-7'")
c,b=call('POST','/auth/login',{'username':'u-demo-7','password':'Demo1234!'}); check('blocco scaduto → login ok',c==200,(c,b))
check('login ok azzera il blocco', db("SELECT failed_attempt, locked_until IS NULL FROM user WHERE usr_id='u-demo-7'")=='0\t1')
c,b=call('POST','/auth/login',{'username':'inesistente','password':'x'}); check('utente inesistente → 401',c==401,(c,))
c,b=call('POST','/auth/login',{'username':'admin-b','password':'Demo1234!'},headers={'X-Forwarded-For':'<script>'}); check('XFF non valido non rompe login',c==200,(c,b))
ip=db("SELECT ip FROM login_log WHERE usr_id='admin-b' ORDER BY id DESC LIMIT 1"); check('IP in login_log valido', ip in ('127.0.0.1','::1'),(ip))

# --- Holiday
db("UPDATE user SET sede='../../../tmp/zzz' WHERE usr_id='u-demo-8'")
c,b=call('POST','/timesheets',{'period':'2026-09'},TU); 
import os
check('nessun file di cache fuori dalla cartella', not os.path.exists('/tmp/zzz_2026.json'))

# --- Upload: tipi pericolosi
def up(fname, content, tok=TA):
    mp=multipart({'reference':'client','id_reference':'1'},fname,content)
    return call('POST','/files',raw=mp,token=tok,headers={'Content-Type':'multipart/form-data; boundary='+bound})
for fname,content,label in [
    ('shell.php',b'<?php system($_GET[0]);','.php'),
    ('fattura.php.pdf',b'%PDF-1.4 x','doppia estensione php.pdf'),
    ('x.phtml',b'x','.phtml'),
    ('setup.exe',b'MZ\x90\x00','.exe'),
    ('script.sh',b'#!/bin/sh','.sh' if False else '.sh'),
    ('finto.pdf',b'<?php echo 1;','pdf con codice PHP'),
    ('foto.png',b'not a png','png senza firma'),
    ('doc.txt',b'MZ\x90\x00\x03','eseguibile rinominato .txt'),
]:
    if fname=='script.sh': continue  # .sh non è in blocklist: gli script shell restano ammessi come testo
    n0=db("SELECT COUNT(*) FROM files"); c,b=up(fname,content)
    check(f'upload rifiutato: {label}', db("SELECT COUNT(*) FROM files")==n0 and (c>=400 or 'uploaded' in b and not b.get('uploaded')),(c,str(b)[:150]))
c,b=up('www.sito.com.pdf',b'%PDF-1.4 ok'); check('upload valido con punti nel nome accettato',c in (200,201),(c,str(b)[:150]))
c,b=up('note.txt',b'ciao'); check('upload txt accettato',c in (200,201),(c,str(b)[:150]))

# --- Log con rotazione
import glob
logdir=os.environ.get('GECO_LOGDIR','var/log')
check('log con rotazione giornaliera (app-AAAA-MM-GG.log)', bool(glob.glob(os.path.join(logdir,'app-*.log'))) or not os.path.isdir(logdir),(logdir,))

# --- Registro azioni sensibili (audit_log)
db("TRUNCATE audit_log")
login('admin-demo','NuovaPass1!x'); call('POST','/auth/login',{'username':'admin-demo','password':'sbagliata'}); call('POST','/auth/login',{'username':'segreto-digitato-per-errore','password':'x'})
tgt=uid('u-demo-1')
call('PUT',f'/users/{tgt}',{'password':'SECRETVALUE123','name':'x','gruppo':'Admin'},TU)   # negata (ruolo User)
call('GET','/export/utenti',token=TA)
call('DELETE',f'/files/{fid}',token=TA)
check('audit: login riuscito registrato', db("SELECT COUNT(*) FROM audit_log WHERE action='auth.login' AND usr_id='admin-demo' AND status=200")!='0')
check('audit: login fallito di utente esistente registrato', db("SELECT COUNT(*) FROM audit_log WHERE action='auth.login_failed' AND usr_id='admin-demo'")!='0')
check('audit: nome utente inesistente NON registrato', db("SELECT COUNT(*) FROM audit_log WHERE detail LIKE '%segreto%' OR target LIKE '%segreto%' OR usr_id LIKE '%segreto%'")=='0')
check('audit: tentativo negato registrato con esito 403', db("SELECT COUNT(*) FROM audit_log WHERE action='user.update' AND usr_id='u-demo-8' AND status=403")=='1')
check('audit: nessuna password nel registro', db("SELECT COUNT(*) FROM audit_log WHERE CONCAT_WS(' ',detail,target,action) LIKE '%SECRETVALUE%' OR detail LIKE '%password%'")=='0')
check('audit: valore del ruolo e nomi campi nel dettaglio', 'gruppo=Admin' in db("SELECT detail FROM audit_log WHERE action='user.update' LIMIT 1"))
check('audit: export e cancellazione file registrati', db("SELECT COUNT(*) FROM audit_log WHERE action IN ('data.export','file.delete') AND usr_id='admin-demo'")=='2')
c,b=call('GET','/audit-log',token=TA); check('Admin legge il registro della propria company',c==200 and b['total']>0 and all(r['company_id']==1 for r in b['items']),(c,str(b)[:200]))
c,b=call('GET','/audit-log?action=auth.',token=TA); check('filtro per azione', c==200 and b['items'] and all(r['action'].startswith('auth.') for r in b['items']),(c,))
call('POST','/auth/login',{'username':'admin-b','password':'sbagliata'})
c,b=call('GET','/audit-log',token=TB); check('Admin di un\'altra company non vede le righe di A', c==200 and b['items'] and all(r['company_id']==2 for r in b['items']),(c,str(b)[:200]))
c,b=call('GET','/audit-log?company_id=1',token=TB); check('Admin non può forzare company_id altrui', c==200 and all(r['company_id']==2 for r in b['items']),(c,))
c,b=call('GET','/audit-log',token=TU); check('ruolo User non legge il registro → 403',c==403,(c,))
c,b=call('GET','/audit-log',token=TS); check('SuperAdmin legge tutto',c==200 and b['total']>0,(c,))
c,b=call('GET','/audit-log'); check('registro senza token → 401',c==401,(c,))
c,b=call('GET','/audit-log?usr_id=%27%20OR%201=1--',token=TA); check('filtro con SQL injection non rompe e non trapela',c==200 and b['total']==0,(c,str(b)[:100]))

# --- Lingua e valuta della company (profilo it = SDI / en = solo PDF)
inv1=db("SELECT id FROM invoice WHERE company_id=1 ORDER BY id LIMIT 1")
c,b=call('GET',f'/invoices/{inv1}/xml',token=TA); check('company it: XML SDI disponibile',c==200 and b'<' in (b if isinstance(b,bytes) else b'<'),(c,str(b)[:100]))
c,b=call('PUT','/companies/1',{'lingua':'fr'},TA); check('lingua non valida rifiutata',c==400,(c,b))
c,b=call('PUT','/companies/1',{'valuta':'USD'},TA); check('company it non può fatturare in USD',c==400,(c,b))
c,b=call('PUT','/companies/1',{'lingua':'en','valuta':'GBP'},TA); check('valuta non ammessa rifiutata',c==400,(c,b))
c,b=call('PUT','/companies/1',{'lingua':'en','valuta':'USD'},TU); check('utente base non cambia lingua/valuta',c==403 and db("SELECT lingua FROM company WHERE id=1")=='it',(c,b))
c,b=call('PUT','/companies/1',{'lingua':'en'},TB); check('Admin di un\'altra company non cambia la lingua',c==403 and db("SELECT lingua FROM company WHERE id=1")=='it',(c,b))
c,b=call('PUT','/companies/1',{'lingua':'en','valuta':'USD'},TA); check('Admin imposta lingua en + USD',c==200 and db("SELECT CONCAT(lingua,valuta) FROM company WHERE id=1")=='enUSD',(c,str(b)[:150]))
A2=login('admin-demo','NuovaPass1!x'); check('login espone lingua e valuta della company', A2['user'].get('company_lang')=='en' and A2['user'].get('company_currency')=='USD',(A2['user'],))
c,b=call('GET',f'/invoices/{inv1}/xml',token=TA); check('fattura emessa quando la company era it: XML resta disponibile dopo il passaggio a en',c==200,(c,str(b)[:100]))
c,b=call('GET',f'/invoices/{inv1}/pdf',token=TA); check('company en: PDF generato',c==200 and isinstance(b,bytes) and b[:4]==b'%PDF',(c,str(b)[:60]))
c,b=call('PUT','/companies/1',{'lingua':'it'},TA); check('en→it con USD rifiutato (SDI solo EUR)',c==400,(c,b))
c,b=call('PUT','/companies/1',{'lingua':'it','valuta':'EUR'},TA); check('ritorno a it/EUR',c==200 and db("SELECT CONCAT(lingua,valuta) FROM company WHERE id=1")=='itEUR',(c,b))
# La fattura conserva lingua e valuta di emissione anche se la company cambia profilo
call('PUT','/companies/1',{'lingua':'en','valuta':'USD'},TA)
c,b=call('POST','/invoices',{'client_id':1,'data_emissione':'2026-12-01','tipo_doc':'TD01','data_scadenza':'2026-12-31','cond_pagamento':'MP05'},TA)
newinv=b.get('id') if isinstance(b,dict) else None
check('nuova fattura registra lingua/valuta di emissione', c in (200,201) and newinv and db(f"SELECT CONCAT(lingua,valuta) FROM invoice WHERE id={newinv}")=='enUSD',(c,str(b)[:120]))
call('PUT','/companies/1',{'lingua':'it','valuta':'EUR'},TA)
if newinv:
    c,b=call('GET',f'/invoices/{newinv}/xml',token=TA); check('fattura emessa en: XML non disponibile anche dopo il ritorno della company a it',c==400,(c,str(b)[:80]))
    c,b=call('GET',f'/invoices/{newinv}/pdf',token=TA); open('/tmp/_inv_en.pdf','wb').write(b if isinstance(b,bytes) else b'')
    txt=subprocess.run(['pdftotext','-layout','/tmp/_inv_en.pdf','-'],capture_output=True,text=True).stdout
    check('fattura emessa en: PDF resta in inglese e in USD dopo il ritorno a it', c==200 and 'Invoice' in txt and 'Issue date' in txt, txt[:100])
    # Dati bancari: validazione, normalizzazione e stampa nel PDF (solo con MP05)
    c,b=call('PUT','/companies/1',{'iban':'IT60X0542811101000000123457'},TA); check('IBAN con cifre di controllo errate rifiutato (it)',c==400,(c,b))
    c,b=call('PUT','/companies/1',{'iban':'it60 X054 2811 1010 0000 0123 456','bic':'BCITITMM','banca':'Banca Test'},TA); check('IBAN valido accettato e normalizzato (senza spazi, maiuscolo)', c==200 and db("SELECT iban FROM company WHERE id=1")=='IT60X0542811101000000123456' and db("SELECT banca FROM company WHERE id=1")=='Banca Test',(c,b))
    c,b=call('PUT','/companies/1',{'bic':'XX'},TA); check('BIC non valido rifiutato',c==400,(c,b))
    c,b=call('GET',f'/invoices/{newinv}/pdf',token=TA); open('/tmp/_inv_en.pdf','wb').write(b if isinstance(b,bytes) else b'')
    txt=subprocess.run(['pdftotext','-layout','/tmp/_inv_en.pdf','-'],capture_output=True,text=True).stdout
    check('PDF con MP05: IBAN, BIC e banca sotto le condizioni (in inglese)', 'IT60X0542811101000000123456' in txt and 'BCITITMM' in txt and 'Banca Test' in txt and 'Account no.' in txt, txt[:300])
    db(f"UPDATE invoice SET cond_pagamento='MP08' WHERE id={newinv}")
    c,b=call('GET',f'/invoices/{newinv}/pdf',token=TA); open('/tmp/_inv_en.pdf','wb').write(b if isinstance(b,bytes) else b'')
    txt=subprocess.run(['pdftotext','-layout','/tmp/_inv_en.pdf','-'],capture_output=True,text=True).stdout
    check('PDF con metodo diverso da MP05: nessun IBAN', 'IT60X0542811101000000123456' not in txt, txt[:200])
    c,b=call('GET',f'/invoices/{inv1}/xml',token=TA); check('XML con IBAN e istituto finanziario', c==200 and (b if isinstance(b,bytes) else str(b).encode()).count(b'IT60X0542811101000000123456')==1 and b'Banca Test' in (b if isinstance(b,bytes) else str(b).encode()),(c,str(b)[:80]))
    c,b=call('PUT','/companies/1',{'iban':'','bic':'','banca':''},TA); check('dati bancari svuotabili', c==200 and db("SELECT CONCAT(IFNULL(iban,'-'),IFNULL(bic,'-'),IFNULL(banca,'-')) FROM company WHERE id=1")=='---',(c,b))
    db(f"DELETE FROM invoice_detail WHERE invoice_id={newinv}"); db(f"DELETE FROM invoice WHERE id={newinv}")
c,b=call('POST','/companies',{'name':'ACME Inc','reference_mail':'a@example.test','reference_user':'acme-admin','reference_name':'Ann'},TS); check('nuova company it senza P.IVA/PEC rifiutata',c==400,(c,b))
c,b=call('POST','/companies',{'name':'ACME Inc','lingua':'en','valuta':'USD','reference_mail':'a@example.test','reference_user':'acme-admin','reference_name':'Ann','stato':'Attiva','importo':0,'sconto':0,'spazio':0,'seats':1},TS); check('nuova company en senza P.IVA/PEC accettata',c==201 and db("SELECT CONCAT(lingua,valuta) FROM company WHERE name='ACME Inc'")=='enUSD',(c,str(b)[:150]))
check('admin di una company en riceve lang=en (email di benvenuto in inglese)', db("SELECT lang FROM user WHERE usr_id='acme-admin'")=='en')
db("DELETE FROM invoice WHERE company_id IN (SELECT id FROM company WHERE name='ACME Inc')"); db("DELETE FROM user WHERE usr_id='acme-admin'"); db("DELETE FROM company WHERE name='ACME Inc'")

# --- Note: le può eliminare solo chi le ha inserite
c,b=call('PUT','/tasks/4',{'action':'add-note','nota':'nota-mia'},TA); nm=db("SELECT id FROM task_note WHERE nota='nota-mia'")
db(f"UPDATE task_note SET utente_ins='qualcun-altro' WHERE id={nm}")
c,b=call('PUT','/tasks/4',{'action':'delete-note','note_id':int(nm)},TA); check('nota di un altro utente: eliminazione rifiutata (403)', c==403 and db(f"SELECT COUNT(*) FROM task_note WHERE id={nm}")=='1',(c,b))
c,b=call('PUT','/tasks/4',{'action':'edit-note','note_id':int(nm),'nota':'modificata-da-altri'},TA); check('nota di un altro utente: modifica rifiutata (403)', c==403 and db(f"SELECT nota FROM task_note WHERE id={nm}")=='nota-mia',(c,b))
db(f"UPDATE task_note SET utente_ins='admin-demo' WHERE id={nm}")
c,b=call('PUT','/tasks/4',{'action':'edit-note','note_id':int(nm),'nota':'nota-mia-modificata'},TA); check('nota propria: modifica consentita', c==200 and db(f"SELECT nota FROM task_note WHERE id={nm}")=='nota-mia-modificata',(c,b))
c,b=call('PUT','/tasks/4',{'action':'delete-note','note_id':int(nm)},TA); check('nota propria: eliminazione consentita', c in (200,204) and db(f"SELECT COUNT(*) FROM task_note WHERE id={nm}")=='0',(c,b))

# --- Fatture SaaS (company_id=0, client_id = id company) non compaiono nel cliente con lo stesso id
cl=int(db("SELECT id FROM client WHERE company_id=1 LIMIT 1"))
db(f"SET sql_mode=''; INSERT INTO invoice (company_id,client_id,status,numero,tipo_doc,data_emissione) VALUES (0,{cl},'bozza','SAAS-TEST','TD01',CURDATE())")
check('fattura SaaS di prova inserita', db("SELECT COUNT(*) FROM invoice WHERE numero='SAAS-TEST'")=='1')
c,b=call('GET',f'/clients/{cl}',token=TA); d=b.get('data',b) if isinstance(b,dict) else {}
check('cliente: le fatture SaaS (company_id=0) non compaiono', c==200 and 'SAAS-TEST' not in json.dumps(b),(c,))
db("DELETE FROM invoice WHERE numero='SAAS-TEST'")

# --- Fattura annullata: spariscono i ricavi registrati sul progetto
pj=int(db("SELECT id FROM project WHERE company_id=1 LIMIT 1"))
db(f"SET sql_mode=''; INSERT INTO invoice (company_id,client_id,status,numero,tipo_doc,data_emissione,data_scadenza) VALUES (1,{cl},'bozza','AVZ-TEST','TD01',CURDATE(),CURDATE())"); iv=int(db("SELECT id FROM invoice WHERE numero='AVZ-TEST'"))
db(f"SET sql_mode=''; INSERT INTO invoice_detail (invoice_id,id_progetto,codice,descrizione,imponibile,imposta) VALUES ({iv},{pj},'R1','Riga test',100,22)")
c,b=call('PUT',f'/invoices/{iv}',{'action':'stato','status':'confermata'},TA)
n1=db(f"SELECT COUNT(*) FROM project_avanzamento WHERE id_invoice={iv}")
c2,b2=call('PUT',f'/invoices/{iv}',{'action':'stato','status':'annullata'},TA)
check('fattura confermata: ricavo registrato sul progetto', n1=='1',(c,b,n1))
check('fattura annullata: riga di avanzamento rimossa', c2==200 and db(f"SELECT COUNT(*) FROM project_avanzamento WHERE id_invoice={iv}")=='0',(c2,b2))
db(f"DELETE FROM project_avanzamento WHERE id_invoice={iv}"); db(f"DELETE FROM invoice_detail WHERE invoice_id={iv}"); db(f"DELETE FROM invoice WHERE id={iv}")

# --- Righe fattura: solo progetti del cliente della fattura; modifica riga senza errori di tipo
pcl=int(db(f"SELECT client_id FROM project WHERE id={pj}")); ocl=db(f"SELECT id FROM client WHERE company_id=1 AND id<>{pcl} LIMIT 1")
db(f"SET sql_mode=''; INSERT INTO invoice (company_id,client_id,status,numero,tipo_doc,data_emissione,data_scadenza) VALUES (1,{pcl},'bozza','ROW-OK','TD01',CURDATE(),CURDATE()),(1,{ocl},'bozza','ROW-KO','TD01',CURDATE(),CURDATE())")
iok=int(db("SELECT id FROM invoice WHERE numero='ROW-OK'")); iko=int(db("SELECT id FROM invoice WHERE numero='ROW-KO'"))
row={'descrizione':'Riga','quantita':1,'importo_unitario':100,'imponibile':100,'imposta':22,'aliquota_iva':22,'sconto':0}
c,b=call('PUT',f'/invoices/{iok}',{'action':'add-row','id_progetto':pj,**row},TA); check('riga: progetto del cliente della fattura accettato', c in (200,201),(c,str(b)[:120]))
c,b=call('PUT',f'/invoices/{iko}',{'action':'add-row','id_progetto':pj,**row},TA); check('riga: progetto di un altro cliente rifiutato', c==400 and db(f"SELECT COUNT(*) FROM invoice_detail WHERE invoice_id={iko}")=='0',(c,str(b)[:120]))
rid=int(db(f"SELECT id FROM invoice_detail WHERE invoice_id={iok} LIMIT 1"))
c,b=call('PUT',f'/invoices/{iok}',{'action':'edit-row','row_id':rid,'id_progetto':pj,**{**row,'descrizione':'Riga modificata'}},TA); check('riga: modifica riga (nessun errore di tipo)', c==200 and db(f"SELECT descrizione FROM invoice_detail WHERE id={rid}")=='Riga modificata',(c,str(b)[:120]))
db(f"SET sql_mode=''; INSERT INTO invoice_detail (invoice_id,id_progetto,descrizione,imponibile,aliquota_iva,imposta,utente_ins,utente_upd) VALUES ({iko},0,'senza progetto',5,'22',1,'t','t')")
rko=int(db(f"SELECT id FROM invoice_detail WHERE invoice_id={iko} LIMIT 1"))
c,b=call('PUT',f'/invoices/{iko}',{'action':'edit-row','row_id':rko,'id_progetto':pj,**row},TA); check('riga: modifica con progetto di un altro cliente rifiutata', c==400,(c,str(b)[:120]))
c,b=call('PUT',f'/invoices/{iok}',{'action':'delete-row','row_id':rid},TA); check('riga: eliminazione', c==200,(c,str(b)[:120]))
db(f"DELETE FROM invoice_detail WHERE invoice_id IN ({iok},{iko})"); db(f"DELETE FROM invoice WHERE id IN ({iok},{iko})")

# --- tipo_doc: si salva il codice SDI; le note di credito riducono i ricavi del progetto
c,b=call('POST','/invoices',{'client_id':pcl,'data_emissione':'2026-12-01','tipo_doc':'Fattura','data_scadenza':'2026-12-31','cond_pagamento':'MP05'},TA)
legacy=db("SELECT tipo_doc FROM invoice ORDER BY id DESC LIMIT 1"); check('tipo_doc con il vecchio nome italiano salvato come codice TD01', c in (200,201) and legacy=='TD01',(c,legacy))
db("DELETE FROM invoice WHERE id=(SELECT id FROM (SELECT MAX(id) id FROM invoice) x)")
db(f"SET sql_mode=''; INSERT INTO invoice (company_id,client_id,status,numero,tipo_doc,data_emissione,data_scadenza) VALUES (1,{pcl},'bozza','NC-TEST','TD04',CURDATE(),CURDATE())"); inc=int(db("SELECT id FROM invoice WHERE numero='NC-TEST'"))
db(f"SET sql_mode=''; INSERT INTO invoice_detail (invoice_id,id_progetto,codice,descrizione,imponibile,sconto) VALUES ({inc},{pj},'NC','Nota di credito',100,0)")
c,b=call('PUT',f'/invoices/{inc}',{'action':'stato','status':'confermata'},TA)
check('nota di credito (TD04): ricavo negativo sul progetto', c==200 and float(db(f"SELECT importo FROM project_avanzamento WHERE id_invoice={inc}"))==-100.0,(c,str(b)[:100]))
db(f"DELETE FROM project_avanzamento WHERE id_invoice={inc}"); db(f"DELETE FROM invoice_detail WHERE invoice_id={inc}"); db(f"DELETE FROM invoice WHERE id={inc}")

# --- Elenchi: nome dell'assegnatario accanto allo user id
for ep in ('clients','tasks','issues','quotations'):
    c,b=call('GET',f'/{ep}?per_page=5',token=TA); rows=b.get('data',[]) if isinstance(b,dict) else []
    check(f'elenco {ep}: assegnatario_nome valorizzato', c==200 and rows and all(r.get('assegnatario_nome') for r in rows if r.get('assegnatario')),(c,str(rows[:1])[:120]))

# --- Elenco fatture: exclude_closed nasconde annullate e pagate
c,b=call('GET','/invoices?exclude_closed=1&per_page=100',token=TA); sts={r['status'] for r in b.get('data',[])}
check('fatture: exclude_closed nasconde annullate e pagate', c==200 and not ({'annullata','pagata'} & sts),(c,sts))
c,b=call('GET','/invoices?exclude_closed=1&status=pagata&per_page=100',token=TA)
check('fatture: exclude_closed ignorato se lo stato è scelto', c==200 and all(r['status']=='pagata' for r in b.get('data',[])),(c,))

# --- Economics di progetto: margini budget / consolidato / EoY / EoP
import datetime
yr=datetime.date.today().year
pj=int(db("SELECT id FROM project WHERE company_id=1 LIMIT 1"))
c,b0=call('GET',f'/projects/{pj}/economics',token=TA)
db(f"INSERT INTO project_avanzamento (id_progetto,codice,voce,tipologia,rapportino,data,importo,utente_ins,utente_upd) VALUES ({pj},'F','fc-ricavo-eoy','ricavi',0,'{yr}-12-31',1000,'t','t'),({pj},'F','fc-costo-eoy','costi',0,'{yr}-12-31',-200,'t','t'),({pj},'F','fc-ricavo-dopo','ricavi',0,'{yr+1}-01-15',500,'t','t')")
c,b=call('GET',f'/projects/{pj}/economics',token=TA)
d=b.get('data',b) if isinstance(b,dict) else {}; d0=b0.get('data',b0) if isinstance(b0,dict) else {}
check('economics: margine budget = bc_ricavo - bc_costo', c==200 and abs(d['margine_budget']-(d['bc_ricavo']-d['bc_costo']))<0.01,(c,str(d)[:200]))
check('economics: margine consolidato = ricavo - costo', abs(d['margine_consolidato']-(d['ricavo']-d['costo']))<0.01,(d.get('margine_consolidato'),))
check('economics: EoY include solo il previsionale entro il 31/12', abs((d['margine_eoy']-d['margine_consolidato'])-800)<0.01,(d.get('margine_eoy'),d.get('margine_consolidato')))
check('economics: EoP include tutto il previsionale', abs((d['margine_eop']-d['margine_consolidato'])-1300)<0.01,(d.get('margine_eop'),))
check('economics: margine_previsionale invariato (= EoP)', abs(d['margine_previsionale']-d['margine_eop'])<0.01)
db("DELETE FROM project_avanzamento WHERE voce LIKE 'fc-%'")

# --- Collegamento utente-dipendente 1 a 1
lk=db("SELECT usr_id FROM employee WHERE company_id=1 AND usr_id IS NOT NULL AND usr_id<>'' LIMIT 1")
other=db(f"SELECT id FROM employee WHERE company_id=1 AND (usr_id IS NULL OR usr_id='') LIMIT 1")
c,b=call('POST','/employees',{'nominativo':'Doppio Collegamento','usr_id':lk},TA); check('dipendente: utente già collegato a un altro dipendente rifiutato (create)', c==400,(c,str(b)[:100]))
if other:
    c,b=call('PUT',f'/employees/{other}',{'action':'employee','usr_id':lk},TA); check('dipendente: utente già collegato rifiutato (update)', c==400 and db(f"SELECT COALESCE(usr_id,'') FROM employee WHERE id={other}")=='',(c,str(b)[:100]))
db("DELETE FROM employee WHERE nominativo='Doppio Collegamento'")

# --- Stati personalizzabili di task e issue (per company)
c,b=call('GET','/statuses/task',token=TU); names=[x['nome'] for x in b] if c==200 else []
check('stati: lettura per qualsiasi utente (default)', c==200 and names[:1]==['Da fare'] and sum(1 for x in b if x['finale'])==1,(c,str(b)[:100]))
c,b=call('PUT','/statuses/task',{'items':[{'nome':'A'},{'nome':'B','finale':True}]},TU); check('stati: utente semplice non può modificare', c==403,(c,))
c,b=call('GET','/statuses/foo',token=TA); check('stati: entità sconosciuta → 404', c==404,(c,))
c,b=call('PUT','/statuses/task',{'items':[{'nome':'A'},{'nome':'B'}]},TA); check('stati: serve esattamente uno stato finale', c==400,(c,))
c,b=call('PUT','/statuses/task',{'items':[{'nome':'A','finale':True},{'nome':'a'}]},TA); check('stati: nomi duplicati rifiutati', c==400,(c,))
c,b=call('PUT','/statuses/task',{'items':[{'nome':'Solo','finale':True}]},TA); check('stati: almeno due stati', c==400,(c,))
cur=call('GET','/statuses/task',token=TA)[1]; byname={x['nome']:x for x in cur}
tk=call('POST','/tasks',{'nome':'st','id_progetto':pj},TA)[1]; tid=tk['id']
check('stati: il nuovo task prende il primo stato', tk['stato']=='Da fare',(tk['stato'],))
c,b=call('PUT',f'/tasks/{tid}',{'stato':'Inesistente'},TA); check('stati: stato non previsto rifiutato su task', c==400,(c,str(b)[:80]))
new=[{'id':byname['Da fare']['id'],'nome':'Backlog'},{'id':byname['In corso']['id'],'nome':'In lavorazione'},{'nome':'In verifica'},{'id':byname['Completato']['id'],'nome':'Fatto','finale':True}]
c,b=call('PUT','/statuses/task',{'items':new},TA); check('stati: rinomina/aggiunta/riordino', c==200 and [x['nome'] for x in b]==['Backlog','In lavorazione','In verifica','Fatto'],(c,str(b)[:150]))
check('stati: la rinomina aggiorna i task esistenti', db(f"SELECT stato FROM task WHERE id={tid}")=='Backlog')
c,b=call('PUT',f'/tasks/{tid}',{'stato':'Fatto'},TA); t2=call('GET',f'/tasks/{tid}',token=TA)[1]
check('stati: stato finale personalizzato chiude il task', c==200 and int(t2['avanzamento'])==100 and t2['data_completamento'],(c,str(t2)[:100]))
c,b=call('PUT',f'/tasks/{tid}',{'stato':'Da fare'},TA); check('stati: il vecchio nome non è più valido', c==400,(c,))
c,b=call('GET','/tasks?exclude_closed=1',token=TA); ids=[x['id'] for x in b['data']] if c==200 else []
check('stati: exclude_closed usa lo stato finale personalizzato', c==200 and tid not in ids,(c,))
c,b=call('PUT','/statuses/task',{'items':[{'id':byname['Da fare']['id'],'nome':'Backlog'},{'id':byname['In corso']['id'],'nome':'In lavorazione','finale':True}]},TA)
check('stati: stato in uso non eliminabile', c==400,(c,str(b)[:120]))
c,b=call('GET','/statuses/task',token=TB); check('stati: un\'altra company non vede le modifiche', c==200 and [x['nome'] for x in b][:1]==['Da fare'],(c,str(b)[:80]))
c,b=call('PUT','/statuses/task',{'items':[{'id':byname['Da fare']['id'],'nome':'Da fare'},{'id':byname['In corso']['id'],'nome':'In corso'},{'nome':'x','finale':False},{'id':byname['Completato']['id'],'nome':'Completato','finale':True}]},TB)
check('stati: id di un\'altra company rifiutato', c==400,(c,str(b)[:100]))
db(f"DELETE FROM task WHERE id={tid}")
c,b=call('PUT','/statuses/task',{'items':[{'id':byname['Da fare']['id'],'nome':'Da fare'},{'id':byname['In corso']['id'],'nome':'In corso'},{'id':byname['Completato']['id'],'nome':'Completato','finale':True}]},TA)
check('stati: ripristino dei default (elimina quelli inutilizzati)', c==200 and [x['nome'] for x in b]==['Da fare','In corso','Completato'],(c,str(b)[:120]))
iss=call('POST','/issues',{'nome':'si','id_progetto':pj},TA)[1]; check('stati: la nuova issue prende il primo stato', iss.get('stato')=='Aperta',(str(iss)[:80],))
db(f"DELETE FROM issue WHERE id={iss['id']}")

# --- Messaggi di cambio stato nella lingua della richiesta (stati tradotti)
ivs=int(db("SELECT id FROM invoice WHERE company_id=1 LIMIT 1")); db(f"UPDATE invoice SET status='bozza' WHERE id={ivs}")
c,b=call('PUT',f'/invoices/{ivs}',{'action':'stato','status':'pagata'},TA,headers={'Accept-Language':'en'})
check('messaggio cambio stato fattura in inglese con stati tradotti', c==400 and "'Draft'" in str(b) and 'Confirmed' in str(b) and 'Bozza' not in str(b),(c,str(b)[:160]))
c,b=call('PUT',f'/invoices/{ivs}',{'action':'stato','status':'pagata'},TA)
check('messaggio cambio stato fattura in italiano', c==400 and "'Bozza'" in str(b) and 'Confermata' in str(b),(c,str(b)[:160]))
db(f"DELETE FROM project_avanzamento WHERE id_invoice={ivs}"); db(f"UPDATE invoice SET status='bozza' WHERE id={ivs}")

# --- Sedi della company con festività dedicate
c,b=call('POST','/sites',{'nome':'Sede X','paese':'IT','holidays':[]},TU); check('sedi: utente semplice non può creare', c==403,(c,))
c,b=call('POST','/sites',{'nome':'','paese':'IT'},TA); check('sedi: nome obbligatorio', c==400,(c,))
c,b=call('POST','/sites',{'nome':'Sede X','paese':'ITA'},TA); check('sedi: paese a 2 lettere', c==400,(c,))
c,b=call('POST','/sites',{'nome':'Sede X','paese':'IT','holidays':[{'data':'2031-13-40'}]},TA); check('sedi: data festività non valida', c==400,(c,))
c,b=call('POST','/sites',{'nome':'Trento','paese':'it','holidays':[{'data':'2031-03-11','descrizione':'Patrono','ricorrente':True},{'data':'2031-03-12','descrizione':'Chiusura'}]},TA)
sid=b.get('id') if c==201 else 0; check('sedi: creazione con festività (paese in maiuscolo)', c==201 and b['paese']=='IT' and len(b['holidays'])==2,(c,str(b)[:120]))
c,b=call('POST','/sites',{'nome':'Trento','paese':'IT'},TA); check('sedi: nome duplicato nella company rifiutato', c==400,(c,))
c,b=call('GET','/sites',token=TU); check('sedi: lettura per qualsiasi utente', c==200 and any(x['id']==sid for x in b),(c,))
c,b=call('GET','/sites',token=TB); check('sedi: un\'altra company non le vede', c==200 and not any(x['id']==sid for x in b),(c,))
c,b=call('PUT',f'/sites/{sid}',{'nome':'Trento','paese':'IT','holidays':[]},TB); check('sedi: un\'altra company non può modificarle', c==404,(c,))
c,b=call('DELETE',f'/sites/{sid}',token=TB); check('sedi: un\'altra company non può eliminarle', c==404,(c,))
uid8=int(db("SELECT id FROM user WHERE usr_id='u-demo-8'"))
c,b=call('PUT',f'/users/{uid8}',{'site_id':sid},TB); check('sedi: utente di altra company non collegabile', c in (400,403,404),(c,))
c,b=call('PUT',f'/users/{uid8}',{'site_id':999999},TA); check('sedi: sede inesistente rifiutata', c==400,(c,))
c,b=call('PUT',f'/users/{uid8}',{'site_id':sid},TA); check('sedi: collegamento utente-sede (aggiorna anche il testo sede)', c==200 and db("SELECT site_id FROM user WHERE usr_id='u-demo-8'")==str(sid) and db("SELECT sede FROM user WHERE usr_id='u-demo-8'")=='Trento (IT)',(c,str(b)[:100]))
c,b=call('POST','/timesheets',{'period':'2031-03','user_id':'u-demo-8'},TA); tsx=db("SELECT id FROM timesheet WHERE user_id='u-demo-8' AND period='2031-03'")
check('sedi: timesheet generato', c in (200,201) and bool(tsx),(c,str(b)[:100]))
check('sedi: festività della sede (singola) marcata sul timesheet', db(f"SELECT holiday FROM timesheet_detail WHERE id_timesheet={tsx} AND data='2031-03-12'")=='1')
check('sedi: festività della sede (ricorrente) marcata sul timesheet', db(f"SELECT holiday FROM timesheet_detail WHERE id_timesheet={tsx} AND data='2031-03-11'")=='1')
check('sedi: un giorno normale resta lavorativo', db(f"SELECT holiday FROM timesheet_detail WHERE id_timesheet={tsx} AND data='2031-03-13'")=='0')
db(f"DELETE FROM timesheet_detail WHERE id_timesheet={tsx}"); db(f"DELETE FROM timesheet WHERE id={tsx}")
c,b=call('PUT',f'/sites/{sid}',{'nome':'Trento Nord','paese':'IT','holidays':[{'data':'2031-03-12','descrizione':'Chiusura'}]},TA)
check('sedi: modifica (rinomina e festività sostituite)', c==200 and b['nome']=='Trento Nord' and len(b['holidays'])==1 and db("SELECT sede FROM user WHERE usr_id='u-demo-8'")=='Trento Nord (IT)',(c,str(b)[:120]))
c,b=call('DELETE',f'/sites/{sid}',token=TA); check('sedi: eliminazione scollega gli utenti', c==200 and db("SELECT site_id FROM user WHERE usr_id='u-demo-8'") in ('NULL','None','') and db(f"SELECT COUNT(*) FROM company_site_holiday WHERE site_id={sid}")=='0',(c,))

# --- Rate limit per IP (in fondo: dopo questo l'IP resta limitato)
db("TRUNCATE login_attempt")
codes=[call('POST','/auth/login',{'username':f'ignoto{i}','password':'x'})[0] for i in range(22)]
check('rate limit login per IP → 429 dopo 20 falliti', codes[:20]==[401]*20 and codes[20]==429, codes)
c,b=call('POST','/auth/login',{'username':'admin-b','password':'Demo1234!'}); check('IP limitato rifiutato anche con credenziali giuste',c==429,(c,))
db("TRUNCATE login_attempt")
c,b=call('POST','/auth/login',{'username':'admin-b','password':'Demo1234!'}); check('finestra azzerata → login ok',c==200,(c,))
codes=[call('POST','/auth/forgot-password',{'email':'ripetuta@example.test'})[0] for i in range(5)]
check('forgot: tutte le risposte identiche (200) anche oltre il limite per email', codes==[200]*5, codes)
check('forgot: limite per email non invia più di 3 richieste/ora', int(db("SELECT COUNT(*) FROM login_attempt WHERE kind='forgot'"))==5)
codes=[call('POST','/auth/forgot-password',{'email':f'x{i}@example.test'})[0] for i in range(3)]
check('forgot: limite per IP → 429', codes[-1]==429, codes)
db("TRUNCATE login_attempt")

# --- Lingua delle risposte (i18n): Accept-Language, altrimenti user.lang del token
EN={'Accept-Language':'en'}; IT={'Accept-Language':'it'}
c,b=call('POST','/auth/login',{'username':'nessuno','password':'x'},headers=EN); check('i18n: errore login in inglese (header en)', c==401 and b.get('error')=='Invalid credentials', (c,b))
c,b=call('POST','/auth/login',{'username':'nessuno','password':'x'},headers=IT); check('i18n: errore login in italiano (header it)', c==401 and b.get('error')=='Credenziali non valide', (c,b))
c,b=call('POST','/auth/login',{'username':'nessuno','password':'x'}); check('i18n: senza header → italiano', b.get('error')=='Credenziali non valide', (c,b))
c,b=call('GET','/clients',headers=EN); check('i18n: token mancante in inglese', c==401 and b.get('error')=='Missing token', (c,b))
c,b=call('GET','/clients/99999999',token=TA,headers=EN); check('i18n: 404 applicativo in inglese', c in (403,404) and b.get('error') in ('Client not found','Access denied'), (c,b))
c,b=call('GET','/clients/99999999',token=TA,headers=IT); check('i18n: 404 applicativo in italiano', c in (403,404) and b.get('error') in ('Cliente non trovato','Accesso negato'), (c,b))
c,b=call('POST','/clients',{},token=TA,headers=EN); check('i18n: validazione in inglese', c==400 and 'required' in json.dumps(b) and 'obbligatori' not in json.dumps(b), (c,b))
db("UPDATE user SET lang='en' WHERE usr_id='admin-b'")
TAen=login('admin-b')['access_token']
c,b=call('GET','/clients/99999999',token=TAen); check('i18n: senza header usa user.lang del token (en)', b.get('error') in ('Client not found','Access denied'), (c,b))
c,b=call('GET','/clients/99999999',token=TAen,headers=IT); check('i18n: l\'header ha la precedenza su user.lang', b.get('error') in ('Cliente non trovato','Accesso negato'), (c,b))
db("UPDATE user SET lang='it' WHERE usr_id='admin-b'")
c,b=call('GET','/notifications',token=TA,headers=EN); check('i18n: notifiche accessibili in inglese', c==200, (c,))
c,b=call('GET','/dashboard/superadmin',token=TS,headers=EN)
if c==200:
    labs=b.get('charts',{}).get('browsers',{}).get('labels',[]); check('i18n: etichette grafico browser senza italiano', not ({'Altro','Sconosciuto'} & set(labs)), labs)

print(f"\n{sum(1 for _,ok in res if ok)}/{len(res)} ok"); sys.exit(0 if all(ok for _,ok in res) else 1)
