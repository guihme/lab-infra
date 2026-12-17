# Etapa 01: Linux de operação

## Objetivo

Permissões, serviços, rede, recursos e NFS.

## O que fiz

### Permissões

Criei `/dados/uploads` com dono `root:users` e modo `775`, e testei a escrita como `www-data` (o usuário do Apache/PHP):

```
$ ls -ld /dados/uploads
drwxrwxr-x 2 root users 4096 /dados/uploads
$ id www-data
uid=33(www-data) gid=33(www-data) groups=33(www-data)
$ sudo -u www-data touch /dados/uploads/teste.txt
touch: cannot touch '/dados/uploads/teste.txt': Permission denied
```

O `www-data` não é o dono (`root`) nem está no grupo `users`, então cai em **outros**, que só têm `r-x`. Sem `w` no diretório não dá para criar arquivo.

**Correção 1, pelo grupo:** `chgrp www-data /dados/uploads`. O `www-data` passa a cair no bloco do grupo (`rwx`):

```
$ sudo -u www-data touch /dados/uploads/teste-grupo.txt
$ ls -ln /dados/uploads
-rw-r--r-- 1 33 33 0 teste-grupo.txt
```

**Correção 2, por ACL:** voltei o grupo para `users` e dei permissão só para o `www-data`, sem mexer em dono e grupo:

```
$ sudo setfacl -m u:www-data:rwx /dados/uploads       # permissão no diretório
$ sudo setfacl -d -m u:www-data:rwx /dados/uploads    # default: herdada pelos arquivos novos
$ ls -ld /dados/uploads
drwxrwxr-x+ 2 root users 4096 /dados/uploads           # o "+" indica ACL
$ getfacl /dados/uploads
user::rwx
user:www-data:rwx
group::rwx
mask::rwx
other::r-x
default:user:www-data:rwx
...
```

| | Dono ou grupo | ACL |
|---|---|---|
| Como | `chown`/`chgrp` | `setfacl` |
| Quantos acessos | um dono e um grupo | vários usuários e grupos |
| Efeito colateral | quem estava no grupo antigo (`users`) perde acesso | não muda dono nem grupo |
| Visibilidade | aparece no `ls -l` | só um `+` no `ls`; precisa de `getfacl` |
| Quando usar | caso simples, um serviço só | pasta compartilhada entre serviços e equipes |

### Serviços

```
systemctl status docker
sudo systemctl restart docker
sudo journalctl -u docker --since "10 min ago"
```

O `journalctl -u` mostra a sequência de subida do daemon (`Daemon has completed initialization`, `API listen on /run/docker.sock`).

### Rede

`ss -tlnp` mostra quem escuta em qual porta: `t` TCP, `l` em escuta, `n` sem resolver nomes, `p` processo.

```
LISTEN 0.0.0.0:22        users:(("sshd",pid=1168,...))
LISTEN 127.0.0.53%lo:53  users:(("systemd-resolve",...))
```

Os três erros de conexão, cada um com uma assinatura diferente no `curl -v`:

| Situação | Mensagem | O que significa |
|---|---|---|
| Porta fechada | `connect to 127.0.0.1 port 9999 failed: Connection refused` | o host respondeu na hora com RST: chegou lá, mas ninguém escuta na porta |
| Nome não resolve | `Could not resolve host: nao-existe.lab` | nem saiu do lugar: falhou no DNS, antes de qualquer conexão |
| Timeout | `Connection timed out after 5000 milliseconds` | o pacote sumiu: firewall descartando (DROP), rota errada ou host desligado |

Nome sobrescrito no `/etc/hosts`:

```
$ echo "127.0.0.1 banco.lab" | sudo tee -a /etc/hosts
$ getent hosts banco.lab
127.0.0.1       banco.lab
$ dig +short banco.lab
(vazio)
```

O `dig` consulta o servidor DNS direto e **ignora o `/etc/hosts`**. Quem usa o `/etc/hosts` é a resolução do sistema (`getent`, `curl`, as aplicações), na ordem definida no `/etc/nsswitch.conf`. Para testar o que a aplicação enxerga, use `getent hosts`.

### Recursos

```
free -h
df -h /
sudo du -xsh /* | sort -h      # o que mais ocupa no disco
sudo dmesg -T | grep -i oom
```

Provoquei o OOM killer com um container limitado a 64 MB alocando memória sem parar:

```
$ docker run --rm -m 64m --memory-swap 64m python:3-alpine python -c "x=[]
while True: x.append(bytearray(10*1024*1024))"
exit=137
$ sudo dmesg -T | grep -i oom
oom-kill:constraint=CONSTRAINT_MEMCG,...,task=python,pid=22591
Memory cgroup out of memory: Killed process 22591 (python) anon-rss:64948kB
```

Exit `137` = 128 + 9 (SIGKILL). `CONSTRAINT_MEMCG` mostra que foi o limite do cgroup do container, e não falta de memória na máquina inteira.

### Disco (LVM)

O instalador do Ubuntu usou só metade do disco no LVM (37 GB de 80 GB). Estendi o volume lógico e o sistema de arquivos de uma vez:

```
$ sudo vgs
  VG        #PV #LV  VSize   VFree
  ubuntu-vg   1   1 <76.95g 38.47g
$ sudo lvextend -r -l +100%FREE /dev/ubuntu-vg/ubuntu-lv
$ df -h /
/dev/mapper/ubuntu--vg-ubuntu--lv   76G  7.8G   65G  11% /
```

O `-r` roda o `resize2fs` junto. Sem ele, o volume cresce, mas o `df` continua mostrando o tamanho antigo.

### NFS

Exportei `/srv/nfs/compartilhado` (dono `gui-linux`, uid 1000) e montei em `/mnt/nfs-cliente`:

```
$ sudo exportfs -v
/srv/nfs/compartilhado  127.0.0.1(sync,...,rw,root_squash,no_all_squash)
$ touch /mnt/nfs-cliente/do-gui.txt                  # ok
$ sudo touch /mnt/nfs-cliente/do-root.txt            # Permission denied
$ sudo -u www-data touch /mnt/nfs-cliente/do-www.txt # Permission denied
$ ls -ln /srv/nfs/compartilhado
-rw-rw-r-- 1 1000 1000 0 do-gui.txt
```

- O NFS (com `sec=sys`) confia no **uid/gid numérico** que o cliente manda, e não no nome. Se o uid 1000 for outra pessoa no cliente, ela vira "dona" dos arquivos.
- `root_squash` (padrão): o root do cliente vira `nobody` (65534) no servidor, por isso até o `sudo` foi negado.
- O `www-data` (33) caiu em "outros" e não tinha `w`, o mesmo raciocínio da pasta `/dados/uploads`.

## O que deu errado e como resolvi

### Problema 1: pasta criada no lugar errado

- **Sintoma:** depois de "criar `/dados/uploads`", o `ls -ld` mostrava `dados/uploads`, sem a barra.
- **Evidência:** `ls -ld /dados/uploads` → `No such file or directory`; a pasta estava em `/home/gui-linux/dados/uploads`.
- **Causa:** usei o caminho relativo (`dados/uploads`) a partir da minha home.
- **Correção:** apaguei a pasta da home e criei de novo com o caminho absoluto.
- **Como evitar:** em comandos de operação, sempre caminho absoluto. Muito chamado do tipo "configurei e não funcionou" é arquivo no lugar errado.

### Problema 2: relógio da VM 34 horas atrasado

- **Sintoma:** `date` mostrava um dia antes do real e `timedatectl` mostrava `System clock synchronized: no`.
- **Evidência:**
  ```
  $ chronyc tracking
  Reference ID    : 5BBD5B70 (ntp-nts-2.ps6.canonical.com)
  System time     : 121997.382812500 seconds slow of NTP time
  ```
  O `timedatectl set-ntp true` não adiantou e `systemd-timesyncd` não existia: no Ubuntu 26.04 quem cuida da hora é o **chrony**.
- **Causa:** a VM ficou suspensa no UTM enquanto o Mac dormia, e o relógio parou. Na volta, o chrony só corrige **devagar** (slew), porque o `makestep 1 3` padrão só permite saltar o relógio nas 3 primeiras atualizações após o boot.
- **Correção:** `sudo chronyc makestep` (zerou na hora) e, para não repetir, `makestep 1 -1` em `/etc/chrony/conf.d/10-vm-suspensa.conf`, que permite saltar sempre que a diferença passar de 1 s.
- **Como evitar:** em VM que é suspensa, permitir o salto. Relógio errado quebra TLS (certificado "ainda não válido" ou "expirado"), tokens com validade e a correlação de logs entre máquinas.

### Problema 3: NFS "access denied by server"

- **Sintoma:** `mount.nfs: access denied by server while mounting 127.0.0.1:/srv/nfs/compartilhado`.
- **Evidência:** o `tee` reclamou `/etc/exports.d/lab.exports: No such file or directory`, e `exportfs -v` saiu vazio: nada estava exportado.
- **Causa:** o diretório `/etc/exports.d` não existe por padrão, então o arquivo do export nunca foi criado.
- **Correção:** `mkdir /etc/exports.d`, criar o arquivo de novo, `exportfs -ra` e conferir com `exportfs -v` antes de montar.
- **Como evitar:** depois de mexer em export, conferir com `exportfs -v`. A mensagem do cliente ("access denied") não diz que o export não existe.

### Problema 4: arquivo escondido embaixo do ponto de montagem

- **Sintoma:** antes do mount funcionar, um `sudo touch /mnt/nfs-cliente/do-root.txt` deu certo.
- **Causa:** sem nada montado, `/mnt/nfs-cliente` é só um diretório local, e o arquivo foi para o disco da VM. Depois do mount ele fica escondido embaixo do NFS e continua ocupando espaço.
- **Correção:** apaguei o arquivo antes de montar.
- **Como evitar:** conferir com `findmnt <ponto>` antes de gravar. É uma causa clássica de "o disco está cheio, mas o `du` não acha".

## Saber explicar

- [x] **Permissão 775 e uid/gid.** Três blocos de `rwx`: dono, grupo e outros (7 = rwx, 5 = r-x). Em diretório, `w` é criar e apagar arquivos e `x` é entrar. O kernel compara números (uid/gid), não nomes, e usa o **primeiro** bloco que se aplica: se você é o dono, valem as permissões do dono, mesmo que o grupo tenha mais.
- [x] **Porta fechada × DNS × timeout.** Refused = chegou e ninguém escuta. Could not resolve = falhou antes, no nome. Timeout = sem resposta, normalmente firewall com DROP ou rota.
- [x] **Como achar o que encheu o disco.** `df -h` para ver qual partição, `du -xsh /* | sort -h` descendo pelas pastas. Se o `df` diz cheio e o `du` não acha, suspeitar de arquivo apagado ainda aberto por um processo (`lsof +L1`) ou de arquivo escondido embaixo de um ponto de montagem.
- [x] **O que é o OOM killer.** Quando falta memória (na máquina ou no limite do cgroup de um container), o kernel mata um processo para se salvar. A evidência fica no `dmesg` (`Killed process`) e o processo sai com 137. Com `CONSTRAINT_MEMCG`, o culpado é o limite do container, não a máquina.

**Pronto quando:** para uma app que não consegue gravar, eu digo com qual usuário o processo roda (`ps -o user,pid,cmd`, `id <usuário>`) e por que não tem permissão (qual dos três blocos se aplica a ele).
