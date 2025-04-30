CREATE DATABASE kmkzclan_energy;
USE kmkzclan_energy;

-- Tabela para armazenar as leituras do medidor
CREATE TABLE leituras (
    id INT AUTO_INCREMENT PRIMARY KEY,
    leitura_kwh FLOAT NOT NULL, -- Valor absoluto da leitura do medidor em kWh
    data_leitura DATE NOT NULL, -- Data da leitura (permite múltiplas no mesmo dia)
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_data_leitura (data_leitura) -- Índice para consultas por data
);

-- Tabela para armazenar configurações (tarifa e orçamento)
CREATE TABLE configuracoes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    tarifa_kwh FLOAT NOT NULL DEFAULT 1.10, -- Tarifa por kWh em R$
    orcamento_mensal FLOAT NOT NULL DEFAULT 280.00, -- Orçamento mensal em R$
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

-- Tabela para armazenar notas/observações relacionadas às leituras
CREATE TABLE notas (
    id INT AUTO_INCREMENT PRIMARY KEY,
    leitura_id INT NOT NULL, -- Relaciona a nota a uma leitura específica
    nota TEXT NOT NULL, -- Texto da observação
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (leitura_id) REFERENCES leituras(id) ON DELETE CASCADE
);

-- Inserir leituras de exemplo (valores absolutos do medidor)
INSERT INTO leituras (leitura_kwh, data_leitura) VALUES
(3700, '2025-04-09'), -- Leitura inicial
(3760, '2025-04-10'), -- Consumo: 60 kWh
(3775, '2025-04-11'), -- Consumo: 15 kWh
(3785, '2025-04-12'), -- Consumo: 10 kWh
(3796, '2025-04-13'); -- Consumo: 11 kWh

-- Inserir configuração inicial
INSERT INTO configuracoes (tarifa_kwh, orcamento_mensal) VALUES (1.10, 280.00);

-- Inserir uma nota de exemplo
INSERT INTO notas (leitura_id, nota) VALUES
(1, 'Início do monitoramento de consumo energético.'),
(4, 'A leitura de hoje foi ajustada manualmente devido a uma falha no medidor.');