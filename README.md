# KMKZ Energy - Sistema de Monitoramento de Consumo de Energia

## Visão Geral

KMKZ Energy é um sistema web desenvolvido para monitorar e analisar o consumo de energia. Ele permite que os usuários registrem leituras de medidores, visualizem tendências de consumo e gerem relatórios. O sistema inclui funcionalidades para visualização de dados, temas de interface do usuário e exportação de dados.

## Funcionalidades

* **Autenticação de Usuário e Gerenciamento de Sessão:** Sessões de usuário seguras para gerenciar o acesso.
* **Proteção CSRF:** Implementado para prevenir ataques de falsificação de solicitações entre sites (CSRF).
* **Gerenciamento de Leituras de Medidor:**
    * Registrar novas leituras de medidor (kWh) com datas e notas opcionais.
    * Validar dados de entrada para garantir a integridade dos dados (por exemplo, leituras não negativas, datas válidas).
    * Prevenir entradas duplicadas ou ilógicas (por exemplo, garantir que as leituras sejam maiores que a leitura anterior, a menos que uma troca de medidor seja indicada).
    * Editar leituras de medidor existentes.
    * Marcar leituras com flags de "troca de relógio".
* **Cálculo de Consumo:**
    * Calcular o consumo de energia diário, semanal e mensal com base nas leituras do medidor.
    * Levar em conta as trocas de medidor ao calcular o consumo.
* **Visualização de Dados:**
    * Gráficos interativos para exibir padrões de consumo de energia.
    * Suporta visualizações diárias, semanais e mensais dos dados de consumo.
* **Relatórios:**
    * Gerar relatórios sobre o consumo de energia para anos específicos.
    * Resumos mensais e anuais de consumo, custos e tendências.
    * Distribuição de dias por consumo.
* **Interface do Usuário:**
    * Modos de tema claro e escuro com persistência de armazenamento local.
    * Design responsivo para vários tamanhos de tela.
    * Bootstrap para layout e componentes.
* **Exportação de Dados:**
    * Exportar o histórico de leituras do medidor para arquivos CSV.
* **Configuração:**
    * Interface de administração para definir a tarifa de energia e o orçamento mensal.
* **Funcionalidades de Progressive Web App (PWA):**
    * Manifesto para instalação como um PWA.

## Tecnologias Utilizadas

* **PHP:** Lógica de backend, interação com o banco de dados e scripts do lado do servidor.
* **MySQL:** Banco de dados para armazenar leituras de medidores, configurações e dados do usuário.
* **JavaScript:** Interatividade do frontend, visualização de dados (Chart.js), gerenciamento de temas e validação de formulários.
* **HTML/CSS:** Estrutura e estilo da interface do usuário.
* **Bootstrap:** Framework CSS para design responsivo e componentes de UI.
* **Chart.js:** Biblioteca para criar gráficos interativos.
* **Docker:** Containerização para desenvolvimento e implantação.

## Arquivos e Suas Funções

* `config.php`: Configurações de conexão com o banco de dados.
* `index.php`: Página principal para registrar e visualizar leituras de medidores, incluindo a exibição de gráficos. Manipula envios de formulários para novas leituras e edições.
* `index2.php`: Página para exibir dados e estatísticas de consumo de energia, incluindo filtragem por período de tempo.
* `relatorio.php`: Gera relatórios de consumo de energia (mensais e anuais).
* `script.js`: JavaScript do lado do cliente para manipulação de gráficos, gerenciamento de temas, validação de formulários e interações da UI.
* `style.css`: Folha de estilo CSS para a aparência do aplicativo.
* `docker-compose.yml`: Configuração do Docker para desenvolvimento local.
* `manifest.json`: Manifesto do aplicativo web para funcionalidade PWA.

## Estrutura do Banco de Dados

O sistema utiliza um banco de dados MySQL com as seguintes tabelas principais:

* `leituras`: Armazena leituras de medidores (kWh), datas e IDs.
* `notas`: Armazena notas associadas às leituras do medidor (por exemplo, trocas de relógio).
* `configuracoes`: Armazena configurações do sistema, como tarifa e orçamento mensal.

## Instalação e Configuração

1.  **Pré-requisitos:**
    * Docker e Docker Compose (se usar o Docker).
    * PHP e MySQL (se configurar manualmente).

2.  **Configuração do Docker (Recomendado):**
    * Clone o repositório.
    * Navegue até o diretório do projeto no seu terminal.
    * Execute `docker-compose up -d` para iniciar os contêineres (MySQL, servidor web PHP e phpMyAdmin).
    * Acesse o aplicativo em `http://localhost`.
    * Acesse o phpMyAdmin em `http://localhost:8080` para gerenciar o banco de dados.

3.  **Configuração Manual:**
    * Clone o repositório para o seu servidor web.
    * Crie um banco de dados MySQL e importe o esquema do banco de dados (você pode precisar criá-lo com base no código PHP).
    * Configure as configurações de conexão do banco de dados em `config.php`.
    * Garanta que seu servidor web atenda aos requisitos para PHP e MySQL.

## Configuração

* **Banco de Dados:** Configure os detalhes de conexão do banco de dados em `config.php`.
* **Tarifa e Orçamento:** Defina a tarifa de energia (por kWh) e o orçamento mensal através da interface de configuração do aplicativo.

## Uso

1.  **Registro de Leituras de Medidor:** Use a página principal (`index.php`) para inserir novas leituras de medidor, datas e notas opcionais.
2.  **Visualização de Consumo:** Visualize dados e gráficos de consumo diário, semanal e mensal.
3.  **Geração de Relatórios:** Gere relatórios para anos específicos para analisar as tendências de uso de energia.
4.  **Gerenciamento de Configurações:** Atualize as taxas de tarifa e os orçamentos conforme necessário.
5.  **Exportação de Dados:** Exporte o histórico de leituras do medidor para CSV para análise externa.

## Considerações de Segurança

* **Proteção CSRF:** O sistema implementa tokens CSRF para proteger contra falsificação de solicitações entre sites.
* **Validação de Entrada:** A validação robusta de entrada é crucial para prevenir injeção de SQL e outras vulnerabilidades.
* **Melhores Práticas de Segurança:** Siga as melhores práticas gerais de segurança para aplicações web PHP e MySQL (por exemplo, senhas seguras, atualizações regulares).

## Áreas para Melhoria

* **Autenticação de Usuário:** Implemente um sistema de autenticação de usuário mais robusto (por exemplo, registro de usuário, login, gerenciamento de senhas).
* **Tratamento de Erros:** Melhore o tratamento e o registro de erros.
* **Otimização de Código:** Revise e otimize o código PHP e JavaScript para desempenho.
* **Testes:** Implemente testes unitários e de integração.
* **Documentação:** Expanda a documentação com explicações mais detalhadas e referências de API (se aplicável).
* **Escalabilidade:** Considere a escalabilidade para conjuntos de dados e bases de usuários maiores.

## Contribuição

Contribuições para o projeto são bem-vindas. Por favor, siga estas diretrizes:

1.  Faça um fork do repositório.
2.  Crie um novo branch para sua funcionalidade ou correção de bug.
3.  Implemente suas alterações.
4.  Teste completamente.
5.  Envie um pull request.

## Licença

\[Especifique a Licença - ex: Licença MIT]

## Agradecimentos

* \[Quaisquer bibliotecas ou frameworks que você deseja reconhecer]
* \[Pessoas que contribuíram para o projeto]

---

**Nota:** Este README fornece uma visão geral abrangente do seu projeto. Lembre-se de personalizá-lo ainda mais com detalhes específicos relevantes para sua implementação, como detalhes do esquema do banco de dados, instruções de configuração específicas para seu ambiente e qualquer outra informação específica do projeto.
