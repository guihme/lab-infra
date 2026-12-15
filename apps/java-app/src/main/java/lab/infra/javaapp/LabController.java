package lab.infra.javaapp;

import jakarta.servlet.http.HttpServletRequest;
import java.lang.management.ManagementFactory;
import java.net.InetAddress;
import java.util.ArrayList;
import java.util.Collections;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.RequestParam;
import org.springframework.web.bind.annotation.RestController;

/**
 * Endpoints do lab. Os de /memoria e /lento existem para provocar falhas de propósito
 * (falta de memória e timeout no proxy). Não use isso fora de um laboratório.
 */
@RestController
public class LabController {

    private static final Logger log = LoggerFactory.getLogger(LabController.class);
    private static final long MB = 1024L * 1024L;

    // Memória retida de propósito, para simular vazamento.
    private static final List<byte[]> retained = Collections.synchronizedList(new ArrayList<>());

    @GetMapping({"/", "/hello"})
    public Map<String, Object> hello() {
        Map<String, Object> body = new LinkedHashMap<>();
        body.put("app", "java-app");
        body.put("mensagem", "Olá do lab-infra");
        body.put("host", hostname());
        return body;
    }

    @GetMapping("/info")
    public Map<String, Object> info(HttpServletRequest request) {
        Runtime rt = Runtime.getRuntime();
        Map<String, Object> body = new LinkedHashMap<>();
        body.put("host", hostname());
        body.put("servidor", request.getServletContext().getServerInfo());
        body.put("java", System.getProperty("java.version"));
        body.put("heapMaximoMb", rt.maxMemory() / MB);
        body.put("heapAlocadoMb", rt.totalMemory() / MB);
        body.put("heapEmUsoMb", (rt.totalMemory() - rt.freeMemory()) / MB);
        body.put("memoriaRetidaMb", retainedMb());
        body.put("cpus", rt.availableProcessors());
        body.put("argumentosJvm", ManagementFactory.getRuntimeMXBean().getInputArguments());
        return body;
    }

    @GetMapping("/memoria")
    public Map<String, Object> allocate(@RequestParam(defaultValue = "50") int mb) {
        for (int i = 0; i < mb; i++) {
            byte[] block = new byte[(int) MB];
            // Escreve no bloco para a memória ser usada de verdade, e não só reservada.
            for (int j = 0; j < block.length; j += 4096) {
                block[j] = 1;
            }
            retained.add(block);
        }
        log.warn("Alocados {} MB de propósito; total retido: {} MB", mb, retainedMb());
        return Map.of("alocadoMb", mb, "totalRetidoMb", retainedMb());
    }

    @GetMapping("/memoria/liberar")
    public Map<String, Object> release() {
        int freed = retainedMb();
        retained.clear();
        System.gc();
        log.info("Liberados {} MB retidos", freed);
        return Map.of("liberadoMb", freed);
    }

    @GetMapping("/lento")
    public Map<String, Object> slow(@RequestParam(defaultValue = "120") int segundos) throws InterruptedException {
        log.info("Requisição lenta de propósito: {} s", segundos);
        Thread.sleep(segundos * 1000L);
        return Map.of("esperouSegundos", segundos);
    }

    private static int retainedMb() {
        return retained.size();
    }

    private static String hostname() {
        try {
            return InetAddress.getLocalHost().getHostName();
        } catch (Exception e) {
            return "desconhecido";
        }
    }
}
