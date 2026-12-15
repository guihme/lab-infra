# Etapa 00: Preparação do ambiente

## Objetivo

VM Linux acessada por SSH com chave, Docker Engine oficial instalado e snapshot do estado limpo.

## O que fiz

- **VM:** Ubuntu Server 26.04 LTS (arm64) no UTM, em um MacBook M1, com 4 vCPU, 8 GB de RAM e disco de 80 GB. Modo *Virtualize* (não emulado) e rede *Shared*.
- **SSH com chave:** reaproveitei a chave `ed25519` do Mac e enviei a pública com `ssh-copy-id`. Ela fica em `~/.ssh/authorized_keys`, com a pasta `.ssh` em `700` e o arquivo em `600`.
- **Login por senha desligado** no servidor SSH, validado com `sshd -t` e `sshd -T` antes do reload, mantendo uma sessão aberta como garantia.
- **Ferramentas:** `git`, `curl`, `htop` e `vim`, depois de `apt update` e `apt upgrade`.
- **Docker Engine pelo repositório oficial** da Docker (não o pacote `docker.io` do Ubuntu), com a chave GPG do repositório e o codinome `resolute`. Teste com `hello-world`.
- **Grupo `docker`:** adicionei o usuário com `usermod -aG docker` e demonstrei por que isso equivale a dar root (abaixo).
- **Snapshot:** clone da VM no UTM (`lab-base-docker-ok`), mantido desligado como imagem base.
- **GitHub:** chave nova gerada na VM e cadastrada como *deploy key* só deste repositório (menor privilégio).

## O que deu errado e como resolvi

### Problema: o servidor continuava aceitando senha depois da mudança

- **Sintoma:** depois de configurar `PasswordAuthentication no`, o teste forçando login sem chave ainda pedia a senha:

  ```
  $ ssh -o PubkeyAuthentication=no gui-linux@192.168.64.4
  gui-linux@192.168.64.4's password:
  ```

- **Evidência:** o valor efetivo do servidor continuava `yes`, e a busca mostrou onde estava cada configuração:

  ```
  $ sudo sshd -T | grep -iE "passwordauthentication|kbdinteractive"
  passwordauthentication yes
  kbdinteractiveauthentication no

  $ sudo grep -rin "passwordauthentication" /etc/ssh/
  /etc/ssh/ssh_config:25:    PasswordAuthentication no
  /etc/ssh/sshd_config:78:#PasswordAuthentication yes
  /etc/ssh/sshd_config.d/50-cloud-init.conf:1:PasswordAuthentication yes
  ```

- **Causa:** foram duas.
  1. Editei o `ssh_config`, que configura o **cliente** (conexões que saem da máquina), em vez do `sshd_config`, que configura o **servidor** (conexões que entram).
  2. O arquivo `50-cloud-init.conf`, criado na instalação, define `PasswordAuthentication yes`. O `sshd_config` inclui a pasta `sshd_config.d/` logo no início, e no SSH **o primeiro valor encontrado vence**. Então, mesmo corrigindo o arquivo principal, o valor do cloud-init continuaria valendo.
- **Correção:** desfiz a mudança no `ssh_config` e _(descreva aqui qual arquivo do `sshd_config.d/` você criou ou alterou)_. Depois validei e recarreguei:

  ```
  $ sudo sshd -t
  $ sudo sshd -T | grep -i passwordauthentication
  passwordauthentication no
  $ sudo systemctl reload ssh

  $ ssh -o PubkeyAuthentication=no gui-linux@192.168.64.4
  gui-linux@192.168.64.4: Permission denied (publickey).
  ```

- **Como evitar:** conferir o valor **efetivo** com `sshd -T` antes e depois de mudar, em vez de confiar no arquivo editado, e procurar drop-ins em `sshd_config.d/`.

### Problema: a instalação do Ubuntu parecia travada em "Installing system"

- **Sintoma:** a tela ficou vários minutos sem mudar.
- **Evidência:** o log completo do instalador ("View full log") mostrava um download em andamento, e não um travamento:

  ```
  Need to get 373 MB of archives.
  Get:3 http://archive.ubuntu.com/ubuntu resolute-updates/main arm64 linux-modules-7.0.0-48-generic [285 MB]
  Get:4 http://archive.ubuntu.com/ubuntu resolute-updates/main arm64 linux-image-7.0.0-48-generic [17.7 MB]
  ```

- **Causa:** o instalador estava baixando o kernel atualizado, e um único pacote tinha 285 MB.
- **Correção:** nenhuma. Bastou esperar.
- **Como evitar:** diante de "parece travado", olhar log e uso de CPU para separar **lento** de **parado** antes de reiniciar qualquer coisa.

### Demonstração: por que o grupo `docker` equivale a root

O cliente `docker` fala com o daemon `dockerd` por um socket. O daemon roda como root, e o socket é gravável pelo grupo `docker`:

```
$ ls -l /var/run/docker.sock
srw-rw---- 1 root docker 0 Dec 14 22:45 /var/run/docker.sock
```

Com o usuário no grupo e **sem sudo**, montei a raiz do servidor num container e entrei nela:

```
$ docker run -it --rm -v /:/host ubuntu chroot /host
# whoami
root
```

Dentro dele foi possível ler o `/etc/shadow`, que fora do container o usuário comum não consegue ler (`Permission denied`). O conteúdo não foi registrado aqui de propósito.

## Pendências

- [ ] A raiz do sistema tem só 37,57 GB dos 80 GB do disco, porque o instalador não usou o volume LVM inteiro. Estender antes das etapas que ocupam mais disco (registry, Sonar, k3s).

## Saber explicar

- [ ] Por que usar chave SSH em vez de senha?
- [ ] Diferença entre `ssh_config` e `sshd_config`.
- [ ] Por que o grupo `docker` equivale a dar root ao usuário?
- [ ] Diferença entre snapshot e backup.
