import os,re,subprocess
os.chdir(os.path.dirname(os.path.abspath(__file__))+'/../..')
LANGS=['','fr','es','it','de','pt-br']
rd=lambda p:open(p).read()
def path(l,f): return 'docs/'+(l+'/' if l else '')+f+'.md'
def blob(p): return subprocess.check_output(['git','hash-object',p],text=True).strip()[:12]
def stamp(f):
    h=blob(path('',f))
    for l in LANGS[1:]:
        p=path(l,f); s=re.sub(r'source_blob: "?\w+"?','source_blob: '+('"%s"'%h if re.fullmatch(r'\d+e?\d*',h) else h),rd(p),count=1); open(p,'w').write(s)
def sub(p,pairs):
    s=rd(p)
    for a,b in pairs:
        assert s.count(a)==1,(p,s.count(a),a[:140]); s=s.replace(a,b)
    open(p,'w').write(s)
def after_block(s,marker,text):
    """inserts text after the fenced block holding marker"""
    i=s.index(marker); j=s.index('\n```\n',i)+5
    return s[:j]+'\n'+text.strip('\n')+'\n'+s[j:]
def heading(s,n,level='## '):
    """offset of the nth heading of a level (0 is the first)"""
    return [m.start() for m in re.finditer('^'+level,s,re.M)][n]
def edit(f,fn):
    for l in LANGS:
        p=path(l,f); s=fn(l,rd(p)); open(p,'w').write(s)
    stamp(f)
