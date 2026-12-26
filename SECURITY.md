# Segurança

## Como reportar uma falha

Não abra uma issue pública: ela mostra a falha para todo mundo antes da correção.

Use o botão **Report a vulnerability** na aba
[Security](https://github.com/devkavod/mucrm-framework/security/advisories/new) do repositório.
A mensagem fica privada entre você e o mantenedor.

Conte o que puder:

- a versão do framework (`php mucrm about` mostra);
- o que a falha permite fazer;
- os passos ou o código para reproduzir.

## O que acontece depois

| Etapa | Prazo |
|---|---|
| Resposta confirmando o recebimento | até 3 dias úteis |
| Avaliação (é falha? qual a gravidade?) | até 7 dias |
| Correção publicada, para falha grave | até 14 dias |

A correção sai numa versão de patch (ex.: 3.4.1) de todas as versões ainda suportadas,
com a falha descrita no [CHANGELOG](CHANGELOG.md) e num aviso de segurança do GitHub.
Quem reportou recebe o crédito, se quiser.

## Versões suportadas

| Versão | Correções de bugs | Correções de segurança |
|---|---|---|
| 3.x (a mais recente) | sim | sim |
| 2.x e anteriores | não | não |

A regra:

- Só a versão menor mais recente recebe correções. Atualizar de uma versão menor para
  outra não quebra o projeto: `composer update` basta. A exceção é uma falha de segurança
  que só se corrige mudando um comportamento; nesse caso, o CHANGELOG diz o que conferir.
- Quando sair uma versão maior (4.0), a última 3.x continua recebendo correções de
  segurança por **12 meses**.
- Mudanças que quebram o projeto só entram em versão maior, explicadas no CHANGELOG.
